<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobState;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\MailboxCheckpoint;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\ProcessedMailboxMessageStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The daily opt-in cleanup, in bounded batches: expired action tokens (30 days after expiry), audit rows
 * older than 24 months, private message files past their floor (with posters uploaded on
 * My events), then receipt-owned Processed-folder mail.
 * This is the only scheduled retention and mailbox-deletion path.
 */
final class RetentionCleanupJob extends Job
{
    private const PHASES = ['tokens', 'audit', 'raw', 'processed', 'done'];
    private const ACTION_TOKEN_RETENTION_DAYS = 30;
    private const AUDIT_LOG_RETENTION_MONTHS = 24;
    /** Posters uploaded on My events removed per daily run; the rest wait for the next one. */
    private const UPLOAD_LIMIT = 100;

    private Closure $settings;
    private Closure $passwordResolver;
    private Closure $mailboxFactory;
    private ?Closure $failureRecorder;

    /**
     * @param callable(): RetentionSettings $settings
     * @param callable(MailboxSettings): string $passwordResolver
     * @param callable(MailboxSettings, string): MailboxInterface $mailboxFactory
     * @param (callable(MailboxSettings, string): void)|null $failureRecorder told when one mailbox's cleanup fails, so the
     *        failure can be shown on that mailbox (not wired yet: today it is only logged)
     */
    public function __construct(
        private RetentionStore $store,
        private ProcessedMailboxMessageStore $processedMessages,
        private MailboxRepository $mailboxes,
        callable $settings,
        callable $passwordResolver,
        callable $mailboxFactory,
        private ClockInterface $clock,
        private int $batchSize = 25,
        ?callable $failureRecorder = null
    ) {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('The retention cleanup batch size must be positive.');
        }

        parent::__construct('retention_cleanup', 'Retention cleanup', 86400);
        $this->settings = Closure::fromCallable($settings);
        $this->passwordResolver = Closure::fromCallable($passwordResolver);
        $this->mailboxFactory = Closure::fromCallable($mailboxFactory);
        $this->failureRecorder = $failureRecorder === null ? null : Closure::fromCallable($failureRecorder);
    }

    public function isDue(DateTimeImmutable $now, JobState $state): bool
    {
        $settings = $this->settings();

        return $settings->configurationError() === null && $settings->hasAnyCleanupEnabled() && parent::isDue($now, $state);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $settings = $this->settings();

        if ($settings->configurationError() !== null || ! $settings->hasAnyCleanupEnabled()) {
            return null;
        }

        [$phase, $cursor] = $this->decode($checkpoint);

        while ($phase !== 'done' && ! $this->enabled($phase, $settings)) {
            [$phase, $cursor] = [self::PHASES[array_search($phase, self::PHASES, true) + 1], 0];
        }

        if ($phase === 'done') {
            return JobStepResult::completeAt(null);
        }

        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $more = match ($phase) {
            'tokens' => $this->pruneRows('action_tokens', 'expires_at', false, $now->modify('-' . self::ACTION_TOKEN_RETENTION_DAYS . ' days'), $cursor),
            'audit' => $this->pruneRows('audit_log', 'created_at', true, $now->modify('-' . self::AUDIT_LOG_RETENTION_MONTHS . ' months'), $cursor),
            'raw' => $this->pruneRawMessages($now, $settings, $cursor),
            'processed' => $this->pruneProcessedFolder($settings, $cursor),
        };

        if ($more !== null) {
            return JobStepResult::continueAt($this->encode($phase, $more));
        }

        do {
            $phase = self::PHASES[array_search($phase, self::PHASES, true) + 1];
        } while ($phase !== 'done' && ! $this->enabled($phase, $settings));

        return $phase === 'done' ? JobStepResult::completeAt(null) : JobStepResult::continueAt($this->encode($phase, 0));
    }

    /** The cursor to resume from, or null when the phase is finished. */
    private function pruneRows(string $table, string $column, bool $strict, DateTimeImmutable $cutoff, int $lastId): ?int
    {
        $ids = $this->store->expiredRowIds($table, $column, $strict, $cutoff->format('Y-m-d H:i:s'), $lastId, $this->batchSize);
        $this->store->deleteRows($table, $ids);

        return count($ids) === $this->batchSize ? max($ids) : null;
    }

    private function pruneRawMessages(DateTimeImmutable $now, RetentionSettings $settings, int $lastId): ?int
    {
        $floor = $now->format('Y-m-d H:i:s');
        $receivedCutoff = $now->modify('-' . $settings->rawRetentionDays() . ' days')->format('Y-m-d H:i:s');

        if ($lastId === 0) {
            $this->store->retryPendingDeletes();
        }

        $ids = $this->store->expiredMessageIds($lastId, $floor, $receivedCutoff, $this->batchSize);

        foreach ($ids as $id) {
            $this->store->removeMessageFiles($id, $floor, $receivedCutoff);
        }

        if (count($ids) === $this->batchSize) {
            return max($ids);
        }

        // ADR 0037: a poster uploaded on My events has no message; the same switch and age apply to it.
        foreach ($this->store->expiredUploadIds($receivedCutoff, self::UPLOAD_LIMIT) as $id) {
            $this->store->removeUploadedFile($id, $floor, $receivedCutoff);
        }

        return null;
    }

    /**
     * Deletes one batch of receipt-owned mail from one mailbox; the cursor is the source id to work on next. A mailbox
     * that fails (no password, unreachable, unreadable folder) is recorded and passed over, so the mailboxes after it are
     * still pruned; it is tried again from the start on the next daily run.
     */
    private function pruneProcessedFolder(RetentionSettings $settings, int $sourceId): ?int
    {
        $mailboxes = $this->mailboxes->findActiveMailboxes();
        usort($mailboxes, static fn (MailboxSettings $a, MailboxSettings $b): int => $a->sourceId <=> $b->sourceId);
        $candidates = array_values(array_filter($mailboxes, static fn (MailboxSettings $m): bool => $m->sourceId >= $sourceId));

        foreach ($candidates as $index => $candidate) {
            try {
                if ($this->pruneMailbox($candidate, $settings) === $this->batchSize) {
                    return $candidate->sourceId; // more may be left in this mailbox
                }
            } catch (Throwable $failure) {
                $this->recordMailboxFailure($candidate, $failure);
            }

            if (isset($candidates[$index + 1])) {
                return $candidates[$index + 1]->sourceId;
            }
        }

        return null;
    }

    /** @return int how many messages this batch found to delete */
    private function pruneMailbox(MailboxSettings $settingsForMailbox, RetentionSettings $settings): int
    {
        $password = ($this->passwordResolver)($settingsForMailbox);

        if (! is_string($password) || trim($password) === '') {
            throw new RuntimeException('No mailbox password is configured.');
        }

        $mailbox = ($this->mailboxFactory)($settingsForMailbox, $password);

        if (! $mailbox instanceof MailboxInterface) {
            throw new RuntimeException('The mailbox factory returned an invalid adapter.');
        }

        try {
            $folder = $settingsForMailbox->processedFolder;
            $uidValidity = $mailbox->uidValidity($folder);

            if ($uidValidity < 1 || $uidValidity > MailboxCheckpoint::MAX_UID) {
                throw new RuntimeException('The mailbox adapter returned an invalid processed-folder UIDVALIDITY value.');
            }

            $this->processedMessages->discardStale($settingsForMailbox, $uidValidity);
            $uids = $this->processedMessages->findExpired(
                $settingsForMailbox,
                $uidValidity,
                $this->clock->now()->modify('-' . $settings->processedRetentionDays() . ' days'),
                $this->batchSize
            );
            sort($uids, SORT_NUMERIC);

            foreach ($uids as $uid) {
                if (! is_int($uid) || $uid < 1 || $uid > MailboxCheckpoint::MAX_UID) {
                    throw new RuntimeException('The processed-mail store returned an invalid message UID.');
                }

                $mailbox->delete($uid, $folder);
                $this->processedMessages->deleteOwned($settingsForMailbox, $uidValidity, $uid);
            }
        } finally {
            $mailbox->close();
        }

        return count($uids);
    }

    private function recordMailboxFailure(MailboxSettings $mailbox, Throwable $failure): void
    {
        $message = 'Processed-folder cleanup failed: ' . ($failure instanceof RuntimeException ? $failure->getMessage() : get_class($failure));
        error_log('[ADCT Parish Intake] Retention cleanup skipped mailbox source ' . $mailbox->sourceId . ' (' . get_class($failure) . ').');

        if ($this->failureRecorder === null) {
            return;
        }

        try {
            ($this->failureRecorder)($mailbox, $message);
        } catch (Throwable) {
            // Recording is best effort; it must not stop the other mailboxes.
        }
    }

    private function enabled(string $phase, RetentionSettings $settings): bool
    {
        return match ($phase) {
            'tokens' => $settings->actionTokenCleanupEnabled(),
            'audit' => $settings->auditCleanupEnabled(),
            'raw' => $settings->rawCleanupEnabled(),
            'processed' => $settings->processedCleanupEnabled(),
            default => true,
        };
    }

    /**
     * The phase and its cursor (a row id, or a source id for the processed phase).
     *
     * @return array{0: string, 1: int}
     */
    private function decode(?string $checkpoint): array
    {
        if ($checkpoint === null || trim($checkpoint) === '') {
            return ['tokens', 0];
        }

        try {
            $value = json_decode($checkpoint, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $failure) {
            throw new RuntimeException('The retention cleanup checkpoint could not be decoded.', 0, $failure);
        }

        $phase = is_array($value) ? ($value['phase'] ?? null) : null;

        if (! is_string($phase) || ! in_array($phase, self::PHASES, true)) {
            throw new RuntimeException('The retention cleanup checkpoint phase is invalid.');
        }

        $cursor = match ($phase) {
            'tokens', 'audit', 'raw' => $value[$phase . '_last_id'] ?? 0,
            'processed' => $value['processed']['source_id'] ?? 0,
            'done' => 0,
        };
        $cursor = filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return [$phase, is_int($cursor) ? $cursor : 0];
    }

    private function encode(string $phase, int $cursor): string
    {
        return json_encode([
            'phase' => $phase,
            'tokens_last_id' => $phase === 'tokens' ? $cursor : 0,
            'audit_last_id' => $phase === 'audit' ? $cursor : 0,
            'raw_last_id' => $phase === 'raw' ? $cursor : 0,
            'processed' => ['source_id' => $phase === 'processed' ? $cursor : 0, 'last_uid' => 0],
        ], JSON_THROW_ON_ERROR);
    }

    private function settings(): RetentionSettings
    {
        $settings = ($this->settings)();

        if (! $settings instanceof RetentionSettings) {
            throw new RuntimeException('The retention settings provider returned an invalid value.');
        }

        return $settings;
    }
}
