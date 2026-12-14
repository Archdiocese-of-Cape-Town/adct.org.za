<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * ADR 0029: unanswered confirmations. Each step first expires up to 10 messages whose last preview is older
 * than the expiry period (drafts become `expired`, their links die), then sends up to 5 single reminders.
 * Every handled message leaves the scan, so a step always makes progress and a run stays short.
 */
final class ConfirmationFollowUpJob extends Job
{
    public const SUBJECT = 'Reminder: please confirm your event';
    private const EXPIRE_BATCH = 10;
    private const REMIND_BATCH = 5;

    /** @var callable(): ConfirmationFollowUpSettings */
    private $settingsProvider;

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly ConfirmationRepository $confirmations,
        private readonly ConfirmationComposer $composer,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepository $queue,
        private readonly ActionTokenService $tokens,
        private readonly AuditLogRepository $audit,
        private readonly ClockInterface $clock,
        callable $settingsProvider
    ) {
        $this->settingsProvider = $settingsProvider;
        parent::__construct('confirmation_follow_ups', 'Remind and expire unanswered confirmations', 3600);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $settings = ($this->settingsProvider)();
        if (! $settings instanceof ConfirmationFollowUpSettings) {
            throw new RuntimeException('The confirmation follow-up settings provider returned an invalid value.');
        }
        $expire = $this->due($settings->expiryDays, false, self::EXPIRE_BATCH);
        foreach ($expire as $messageId) {
            $this->expire($messageId, $settings->expiryDays);
        }
        if ($expire !== []) {
            return JobStepResult::continueAt(null);
        }
        $remind = $this->due($settings->reminderDays, true, self::REMIND_BATCH);
        foreach ($remind as $messageId) {
            $this->remind($messageId, $settings->expiryDays);
        }

        return $remind === [] ? null : JobStepResult::continueAt(null);
    }

    /** @return list<int> messages still waiting on their submitter whose last preview is $days old */
    private function due(int $days, bool $unreminded, int $limit): array
    {
        $cutoff = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $rows = $this->rows($this->database->prepare(
            'SELECT m.id FROM ' . $this->table('adct_pi_inbound_messages') . ' m'
            . ' WHERE m.confirmation_sent_at <= %s AND m.confirmation_status IN (%s, %s)'
            . ($unreminded ? ' AND m.confirmation_reminded_at IS NULL' : '')
            . ' AND EXISTS (SELECT 1 FROM ' . $this->table('adct_pi_event_candidates') . ' c WHERE c.message_id = m.id AND c.status = %s)'
            . ' ORDER BY m.confirmation_sent_at ASC, m.id ASC LIMIT %d',
            $cutoff, 'queued', 'sent', 'draft', $limit
        ));

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    private function expire(int $messageId, int $days): void
    {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->rows($this->database->prepare(
            'SELECT id FROM ' . $this->table('adct_pi_event_candidates') . ' WHERE message_id = %d AND status = %s ORDER BY id ASC',
            $messageId, 'draft'
        )));
        $now = $this->now();
        $this->execute('START TRANSACTION');
        try {
            foreach ($ids as $id) {
                if ($this->execute($this->database->prepare(
                    'UPDATE ' . $this->table('adct_pi_event_candidates')
                    . ' SET status = %s, decided_by = %s, decided_at = %s, decision_note = %s, updated_at = %s WHERE id = %d AND status = %s',
                    'expired', 'system', $now, 'confirmation_expired', $now, $id, 'draft'
                )) === 1) {
                    $this->audit->write('system', AuditAction::CONFIRMATION_EXPIRED, 'event_candidate', $id, [
                        'message_id' => $messageId, 'days' => $days,
                    ]);
                }
            }
            $this->tokens->revoke([ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY, ActionTokenPurpose::EDIT], 'event_candidate', $ids);
            $this->tokens->revoke([ActionTokenPurpose::CONFIRM], 'inbound_message', [$messageId]);
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->execute('ROLLBACK');
            throw $failure;
        }
    }

    /** One reminder to the original recipient; marked done even when it cannot be sent, so it never repeats. */
    private function remind(int $messageId, int $expiryDays): void
    {
        $sentAt = (string) ($this->rows($this->database->prepare(
            'SELECT confirmation_sent_at FROM ' . $this->table('adct_pi_inbound_messages') . ' WHERE id = %d',
            $messageId
        ))[0]['confirmation_sent_at'] ?? '');
        // Counted from the preview, so a late cron run never promises more time than is left.
        $expiresAt = (new \DateTimeImmutable($sentAt === '' ? 'now' : $sentAt, new DateTimeZone('UTC')))->modify('+' . $expiryDays . ' days');
        $daysLeft = max(1, intdiv($expiresAt->getTimestamp() - $this->clock->now()->getTimestamp(), 86400));
        $groupKey = 'confirmation-reminder:' . $messageId . ':' . preg_replace('/\D/', '', $sentAt);
        $original = $this->queue->findAllByGroupKey('confirmation:' . $messageId)[0] ?? null;
        try {
            $batch = $this->confirmations->draftBatch($messageId);
            if ($batch !== null && $original !== null && $original->status === MailQueueStatus::SENT && $this->queue->findAllByGroupKey($groupKey) === []) {
                $notice = 'We have not yet heard back about the event details below. Please check them and press Confirm, '
                    . 'or reply with corrections. Unless confirmed, they expire in ' . $daysLeft . ($daysLeft === 1 ? ' day' : ' days') . ' and will not be published.';
                $this->mailer->enqueue($this->composer->compose($batch, $original->email->recipient, $groupKey, $notice, self::SUBJECT));
            }
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Confirmation reminder skipped for message ' . $messageId . ' (' . get_class($failure) . ').');
        }
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_inbound_messages') . ' SET confirmation_reminded_at = %s, updated_at = %s WHERE id = %d',
            $this->now(), $this->now(), $messageId
        ));
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('Unanswered confirmations could not be read.');
        }

        return array_values($rows);
    }

    private function execute(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('An unanswered confirmation could not be updated.');
        }

        return $result;
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The database prefix is invalid.');
        }

        return '`' . $prefix . $suffix . '`';
    }
}
