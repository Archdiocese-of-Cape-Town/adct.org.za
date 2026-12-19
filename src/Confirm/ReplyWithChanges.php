<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Ingestion\AuthenticationResults;
use ADCT\ParishIntake\Core\Ingestion\EmailAddressSafety;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\ParseOutcome;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * ADR 0029: an inbound email whose In-Reply-To or References names one of our confirmation emails, from the
 * address it went to (or a verified contact of the event's parish), is read as changes to that confirmation's
 * draft. The parsed date, time, end and place are applied through the reviewer's edit validator, the old links
 * die, and a fresh preview goes back to the sender, who must still press Confirm. Nothing is published here.
 * Not final: the processing job's tests replace it.
 */
class ReplyWithChanges
{
    /** Values the parser read from the reply's own words; guesses and fallbacks are never applied. */
    private const TRUSTED_ORIGINS = ['explicit', 'labelled', 'context', 'directory_verified', 'directory_text'];
    private const UNTRUSTED_FLAGS = ['masthead_fallback', 'masthead_subject', 'sender_fallback', 'unanchored_parish_match', 'no_date_context'];
    private const VENUE_DETAILS = ['venue_id', 'venue_address', 'venue_suburb', 'venue_latitude', 'venue_longitude', 'venue_match'];
    public const SUBJECT = 'Updated event preview — please check and confirm';
    /** Updated previews per confirmation, so a responder that answers every email cannot loop with us. */
    public const MAX_PREVIEWS = 5;

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly MailQueueRepository $queue,
        private readonly ConfirmationRepository $confirmations,
        private readonly ConfirmationComposer $composer,
        private readonly MailerInterface $mailer,
        private readonly ActionTokenService $tokens,
        private readonly AuditLogRepository $audit,
        private readonly ClockInterface $clock,
        private readonly CandidateEditValidator $validator = new CandidateEditValidator(),
        private readonly EmailAddressSafety $addressSafety = new EmailAddressSafety()
    ) {
    }

    /**
     * Handles $reply when it answers one of our confirmations; returns the operator note for the reply message,
     * or null when it is not such a reply (the caller then processes it as a new email).
     */
    public function handle(int $replyMessageId, Message $reply, ParseOutcome $outcome): ?string
    {
        $target = $this->confirmationFor($reply);
        $replyRow = $target === null ? null : $this->row($this->database->prepare(
            'SELECT sender_email, auth_results, is_auto_reply FROM ' . $this->table('adct_pi_inbound_messages') . ' WHERE id = %d',
            $replyMessageId
        ));
        $sender = strtolower(trim((string) ($replyRow['sender_email'] ?? '')));
        if ($target === null || $replyRow === null || ! $this->addressSafety->isSafeConfirmationAddress($sender)
            || ! empty($replyRow['is_auto_reply']) || $this->dmarcFailed($replyRow['auth_results'] ?? null)) {
            return null;
        }
        [$messageId, $recipient, $onlyCandidate] = $target;
        $message = $this->row($this->database->prepare(
            'SELECT confirmation_status FROM ' . $this->table('adct_pi_inbound_messages') . ' WHERE id = %d',
            $messageId
        ));
        $drafts = $this->rows($this->database->prepare(
            'SELECT id, parish_id, fields, recurrence FROM ' . $this->table('adct_pi_event_candidates')
            . ' WHERE message_id = %d AND status = %s' . ($onlyCandidate === null ? '' : ' AND id = %d') . ' ORDER BY id ASC LIMIT 50',
            ...[$messageId, 'draft', ...($onlyCandidate === null ? [] : [$onlyCandidate])]
        ));
        if (! in_array($message['confirmation_status'] ?? null, ['queued', 'sent'], true) || $drafts === []) {
            return null;
        }
        $parsed = array_map(static fn ($candidate): array => $candidate->toArray()['fields'] ?? [], $outcome->getCandidates());
        $candidate = $this->pick($drafts, $parsed);
        $parishes = array_map(static fn (array $row): int => (int) ($row['parish_id'] ?? 0), $candidate === null ? $drafts : [$candidate]);
        if ($sender !== strtolower(trim($recipient)) && ! $this->verifiedForAll($sender, $parishes)) {
            return null;
        }

        if ($this->previewLimitReached($messageId, $replyMessageId)) {
            // Applying the change would revoke the submitter's links with no fresh preview to replace them.
            $this->audit->write($sender, AuditAction::SUBMITTER_REPLIED, 'event_candidate', (int) ($candidate['id'] ?? $drafts[0]['id']), [
                'reply_message_id' => $replyMessageId, 'changed_fields' => [], 'reason' => 'preview_limit_reached',
            ]);

            return sprintf(
                'Reply to the confirmation email for message #%d: not applied. This confirmation has had %d previews already, so the existing links still work.',
                $messageId,
                self::MAX_PREVIEWS
            );
        }

        $changed = $candidate === null ? [] : $this->apply($candidate, $parsed, $sender, $replyMessageId, $messageId);
        if ($changed !== []) {
            $this->restartClock($messageId); // a reply that changed nothing (an autoresponder, say) cannot keep it alive
        }
        if ($candidate === null) {
            $this->audit->write($sender, AuditAction::SUBMITTER_REPLIED, 'event_candidate', (int) $drafts[0]['id'], [
                'reply_message_id' => $replyMessageId, 'changed_fields' => [], 'reason' => 'which_event_unclear',
            ]);
        }
        $sent = $this->sendPreview($messageId, $candidate === null ? null : (int) $candidate['id'], $sender, $replyMessageId, $reply->getMessageId(), $changed, $candidate === null);

        return sprintf(
            'Reply to the confirmation email for message #%d: %s. %s',
            $messageId,
            $changed === [] ? 'no change could be read from it' : 'changed ' . implode(', ', $changed) . ' on event #' . (int) $candidate['id'],
            match ($sent) {
                true => 'An updated preview was sent to the sender.',
                false => 'The updated preview was already queued.',
                null => 'No preview was sent: this confirmation has had ' . self::MAX_PREVIEWS . ' already.',
            }
        );
    }

    /**
     * The newest of our confirmation emails the reply names: [inbound message, its recipient, one candidate or null].
     *
     * @return array{0: int, 1: string, 2: ?int}|null
     */
    private function confirmationFor(Message $reply): ?array
    {
        preg_match_all('/<[^<>\s]{1,250}>/', (string) $reply->getInReplyTo() . ' ' . (string) $reply->getReferences(), $matches);
        foreach ($this->queue->findByMessageIds(array_slice(array_reverse($matches[0]), 0, 20)) as $record) {
            $found = $this->messageOf($record);
            if ($found !== null) {
                return [$found[0], $record->email->recipient, $found[1]];
            }
        }

        return null;
    }

    /** @return array{0: int, 1: ?int}|null */
    private function messageOf(MailQueueRecord $record): ?array
    {
        $key = (string) $record->email->groupKey;
        if (preg_match('/\Aconfirmation(?:-reply|-reminder)?:(\d+)(?::\d+)?\z/D', $key, $m) === 1) {
            return [(int) $m[1], null];
        }
        if (preg_match('/\Aconfirmation-resend:(\d+):\d+\z/D', $key, $m) === 1) {
            $row = $this->row($this->database->prepare(
                'SELECT message_id FROM ' . $this->table('adct_pi_event_candidates') . ' WHERE id = %d',
                (int) $m[1]
            ));

            return (int) ($row['message_id'] ?? 0) > 0 ? [(int) $row['message_id'], (int) $m[1]] : null;
        }

        return null;
    }

    /**
     * The draft the reply is about: the only one, or the one whose title the reply repeats.
     *
     * @param list<array<string, mixed>> $drafts
     * @param list<array<string, mixed>> $parsed
     * @return array<string, mixed>|null
     */
    private function pick(array $drafts, array $parsed): ?array
    {
        if (count($drafts) === 1) {
            return $drafts[0];
        }
        $titles = array_filter(array_map(static fn (array $fields): string => self::normal($fields['title'] ?? ''), $parsed));
        $matches = array_values(array_filter($drafts, static fn (array $row): bool => in_array(
            self::normal(CandidateFieldSet::decodeFields($row['fields'] ?? null)['title'] ?? ''),
            $titles,
            true
        )));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Writes the reply's changes through the edit validator in one transaction with its audit row.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $parsed
     * @return list<string> the changed field names
     */
    private function apply(array $row, array $parsed, string $sender, int $replyMessageId, int $messageId): array
    {
        $stored = CandidateFieldSet::decodeFields($row['fields'] ?? null);
        $recurrence = CandidateFieldSet::decodeFields($row['recurrence'] ?? null);
        $merged = self::merge($stored, self::changes($parsed, (int) ($row['parish_id'] ?? 0)));
        $result = $this->validator->validate($merged, $recurrence, CandidateFieldSet::fromFields($merged, $recurrence)->toInputs());
        $fields = $result->hasErrors() ? $stored : $result->values;
        $changed = array_values(array_filter(
            ['event_date', 'event_time', 'event_end_date', 'event_end_time', 'venue', 'venue_id'],
            static fn (string $key): bool => ($fields[$key] ?? null) !== ($stored[$key] ?? null)
        ));
        // ADR 0032: the sender stated these, so they are no longer the AI's.
        $fields = AiFilledFields::without($fields, $changed);
        $id = (int) $row['id'];
        $now = $this->now();
        $this->execute('START TRANSACTION');
        try {
            if ($changed !== []) {
                if ($this->execute($this->database->prepare(
                    'UPDATE ' . $this->table('adct_pi_event_candidates') . ' SET fields = %s, updated_at = %s WHERE id = %d AND status = %s',
                    json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $now,
                    $id,
                    'draft'
                )) !== 1) {
                    throw new RuntimeException('The event changed before the reply could be applied.');
                }
                // The old links would confirm details the sender has not seen.
                $this->tokens->revoke([ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY, ActionTokenPurpose::EDIT], 'event_candidate', [$id]);
                $this->tokens->revoke([ActionTokenPurpose::CONFIRM], 'inbound_message', [$messageId]);
            }
            $this->audit->write($sender, AuditAction::SUBMITTER_REPLIED, 'event_candidate', $id, [
                'reply_message_id' => $replyMessageId,
                'changed_fields' => $changed,
                'rejected' => $result->hasErrors() ? array_keys($result->errors) : [],
            ]);
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->execute('ROLLBACK');
            throw $failure;
        }

        return $changed;
    }

    /**
     * The date, time, end and place the reply states, first value wins.
     *
     * @param list<array<string, mixed>> $parsed
     * @return array<string, mixed>
     */
    private static function changes(array $parsed, int $parishId): array
    {
        $changes = [];
        foreach ($parsed as $fields) {
            $evidence = is_array($fields['field_confidence']['fields'] ?? null) ? $fields['field_confidence']['fields'] : [];
            $trusted = static fn (string $key): bool => is_string($fields[$key] ?? null) && trim($fields[$key]) !== ''
                && in_array($evidence[$key]['origin'] ?? null, self::TRUSTED_ORIGINS, true)
                && array_intersect((array) ($evidence[$key]['flags'] ?? []), self::UNTRUSTED_FLAGS) === [];
            foreach (['event_date' => 'event_end_date', 'event_time' => 'event_end_time'] as $start => $end) {
                if (! array_key_exists($start, $changes) && $trusted($start)) {
                    $changes[$start] = $fields[$start];
                    $changes[$end] = is_string($fields[$end] ?? null) && $fields[$end] !== '' ? $fields[$end] : null;
                }
            }
            if (! array_key_exists('venue', $changes) && $trusted('venue')) {
                $changes['venue'] = $fields['venue'];
                // A directory venue is kept only when it belongs to the event's own parish.
                $sameParish = $parishId > 0 && (int) ($fields['parish_id'] ?? 0) === $parishId && (int) ($fields['venue_id'] ?? 0) > 0;
                foreach (self::VENUE_DETAILS as $key) {
                    $changes[$key] = $sameParish ? ($fields[$key] ?? null) : null;
                }
            }
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $changes null removes the key
     * @return array<string, mixed>
     */
    private static function merge(array $stored, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($stored[$key]);
            } else {
                $stored[$key] = $value;
            }
        }
        if (isset($changes['event_time'])) {
            $stored['all_day'] = false;
        }

        return $stored;
    }

    /** A reply restarts the reminder and expiry clock, like a first preview (ADR 0029). */
    private function restartClock(int $messageId): void
    {
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_inbound_messages')
            . ' SET confirmation_sent_at = %s, confirmation_reminded_at = NULL, updated_at = %s WHERE id = %d',
            $this->now(),
            $this->now(),
            $messageId
        ));
    }

    /** Whether this confirmation has had MAX_PREVIEWS fresh previews and this reply is not one of them. */
    private function previewLimitReached(int $messageId, int $replyMessageId): bool
    {
        if ($this->queue->findAllByGroupKey('confirmation-reply:' . $messageId . ':' . $replyMessageId) !== []) {
            return false;
        }
        $previews = $this->row($this->database->prepare(
            'SELECT COUNT(*) AS total FROM ' . $this->table('adct_pi_mail_queue') . ' WHERE group_key LIKE %s',
            $this->database->escapeLike('confirmation-reply:' . $messageId . ':') . '%'
        ));

        return (int) ($previews['total'] ?? 0) >= self::MAX_PREVIEWS;
    }

    /**
     * @param list<string> $changed
     * @return bool|null false when already queued, null when the confirmation has had MAX_PREVIEWS
     */
    private function sendPreview(int $messageId, ?int $candidateId, string $sender, int $replyMessageId, ?string $replyHeader, array $changed, bool $unclear): ?bool
    {
        $groupKey = 'confirmation-reply:' . $messageId . ':' . $replyMessageId;
        if ($this->queue->findAllByGroupKey($groupKey) !== []) {
            return false;
        }
        if ($this->previewLimitReached($messageId, $replyMessageId)) {
            return null;
        }
        $batch = $this->confirmations->draftBatch($messageId, $candidateId, $replyHeader)
            ?? throw new RuntimeException('The event to preview is no longer waiting for confirmation.');
        $notice = match (true) {
            $unclear => 'Thank you for your reply. We could not tell which event it was about, so nothing was changed.',
            $changed === [] => 'Thank you for your reply. We could not read a new date, time or place in it, so nothing was changed.',
            default => 'Thank you for your reply. We updated: ' . implode(', ', array_map(self::label(...), $changed)) . '.',
        } . ' Your reply does not confirm the event: please check the details below and press Confirm.';
        $this->mailer->enqueue($this->composer->compose($batch, $sender, $groupKey, $notice, self::SUBJECT));

        return true;
    }

    /** @param list<int> $parishIds */
    private function verifiedForAll(string $email, array $parishIds): bool
    {
        foreach (array_unique($parishIds) as $parishId) {
            if ($parishId < 1 || $this->row($this->database->prepare(
                'SELECT id FROM ' . $this->table('adct_pi_parish_contacts') . ' WHERE email = %s AND parish_id = %d AND trust = %s LIMIT 1',
                $email,
                $parishId,
                'verified'
            )) === null) {
                return false;
            }
        }

        return true;
    }

    private function dmarcFailed(mixed $json): bool
    {
        try {
            return is_string($json) && $json !== '' && AuthenticationResults::fromJson($json)->hasReportedDmarcFailure();
        } catch (Throwable) {
            return true;
        }
    }

    private static function label(string $field): string
    {
        return ['event_date' => 'date', 'event_time' => 'time', 'event_end_date' => 'end date', 'event_end_time' => 'end time', 'venue' => 'place', 'venue_id' => 'venue'][$field] ?? $field;
    }

    private static function normal(mixed $value): string
    {
        return is_string($value) ? strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value))) : '';
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('A reply could not be matched to its confirmation.');
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('A reply could not be matched to its confirmation.');
        }

        return array_values($rows);
    }

    private function execute(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('A reply with changes could not be saved.');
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
