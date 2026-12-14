<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Directory\SenderLookup;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ingestion\InboundHeaderBlockParser;
use ADCT\ParishIntake\Core\Ingestion\InvalidInboundHeaderBlockException;
use ADCT\ParishIntake\Core\Ingestion\PermanentInboundHeaderReadException;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Review\ReviewQueueRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Exception;
use JsonException;
use LogicException;
use RuntimeException;

/** Reads what a confirmation email is built from, and records what happened to it. */
class ConfirmationRepository
{
    private const MESSAGE_COLUMNS = 'm.id, m.source_id, m.sender_email, m.sender_name, m.subject,'
        . ' m.received_at, m.raw_path, m.is_auto_reply';
    private const CANDIDATE_COLUMNS = 'fields, recurrence, confidence, notes, match_kind, match_event_id';

    /** @param ?Closure(): ReviewQueueRepository $reviewQueue the resend booking, resolved on first use */
    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly ParishContactRepository $contacts,
        private readonly PrivateStorage $headerStorage,
        private readonly InboundHeaderBlockParser $headerParser = new InboundHeaderBlockParser(),
        private readonly DateTimeZone $timezone = new DateTimeZone('Africa/Johannesburg'),
        private readonly ?Closure $reviewQueue = null
    ) {
    }

    /**
     * The oldest parsed message still owed a confirmation, with its draft candidates. Without drafts (only
     * repeats) or without readable stored headers it comes back empty, with the reason, so it is recorded.
     */
    public function nextPending(): ?ConfirmationBatch
    {
        [$messages, $candidates] = [$this->table('adct_pi_inbound_messages'), $this->table('adct_pi_event_candidates')];
        $message = $this->row($this->database->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . " FROM {$messages} m"
            . ' WHERE m.status = %s AND m.confirmation_status IS NULL'
            . " AND EXISTS (SELECT 1 FROM {$candidates} c WHERE c.message_id = m.id AND c.status IN (%s, %s))"
            . ' ORDER BY m.id ASC LIMIT 1',
            'parsed',
            'draft',
            'duplicate'
        ), 'A pending event confirmation preview could not be selected.');
        if ($message === null) {
            return null;
        }
        $messageId = $this->int($message['id'] ?? null);
        $rows = $this->rows($this->database->prepare(
            'SELECT id, ' . self::CANDIDATE_COLUMNS . " FROM {$candidates} WHERE message_id = %d AND status = %s"
            . ' ORDER BY block_index ASC, id ASC',
            $messageId,
            'draft'
        ), 'The event candidates for a confirmation preview could not be read.');
        if ($rows === []) {
            $duplicates = $this->rows($this->database->prepare(
                "SELECT id FROM {$candidates} WHERE message_id = %d AND status = %s LIMIT 1",
                $messageId,
                'duplicate'
            ), '');
            if ($duplicates === []) {
                throw new RuntimeException('A pending confirmation message no longer has reviewable candidates.');
            }

            return $this->batch($message, [], ConfirmationReason::DUPLICATE);
        }

        return $this->batch($message, array_map($this->candidate(...), $rows), required: true);
    }

    /** Records the first send's outcome once; a retry may only confirm the same outcome. */
    public function recordResult(int $messageId, ConfirmationResult $result, DateTimeImmutable $recordedAt): void
    {
        if ($messageId < 1) {
            throw new RuntimeException('A confirmation preview result needs a valid inbound message ID.');
        }
        $messages = $this->table('adct_pi_inbound_messages');
        [$status, $reason] = [$result->outcome->value, $result->reason?->value];
        $utc = $recordedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // A queued or sent email starts the reminder and expiry clock (ADR 0029).
        $sent = in_array($result->outcome, [ConfirmationOutcome::QUEUED, ConfirmationOutcome::SENT], true);
        $arguments = [$status, ...($reason === null ? [] : [$reason]), ...($sent ? [$utc] : [])];
        $this->database->clearLastError();
        $updated = $this->database->query($this->database->prepare(
            "UPDATE {$messages} SET confirmation_status = %s, confirmation_reason = " . ($reason === null ? 'NULL' : '%s')
            . ', confirmation_sent_at = ' . ($sent ? '%s' : 'NULL')
            . ', updated_at = %s WHERE id = %d AND status = %s AND confirmation_status IS NULL',
            ...[...$arguments, $utc, $messageId, 'parsed']
        ));
        if ($updated === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The confirmation preview outcome could not be recorded.');
        }
        if ($updated === 1) {
            return;
        }
        $current = $this->row($this->database->prepare(
            "SELECT confirmation_status, confirmation_reason FROM {$messages} WHERE id = %d LIMIT 1",
            $messageId
        ), 'The confirmation preview outcome changed before it could be recorded.');
        if (($current['confirmation_status'] ?? null) !== $status || ($current['confirmation_reason'] ?? null) !== $reason) {
            throw new RuntimeException('The confirmation preview outcome changed before it could be recorded.');
        }
    }

    /**
     * Claims a reviewer's resend (cooldown, scope and audit row in one transaction) and returns a batch of
     * just that candidate, built from its current stored fields whatever its status.
     *
     * @throws ResendCooldown inside the cooldown
     * @throws DomainException out of scope, or no saved fields to send
     */
    public function claimResend(
        int $candidateId,
        int $userId,
        string $actor,
        bool $reviewer,
        DateTimeImmutable $requestedAt,
        int $cooldownSeconds
    ): ConfirmationBatch {
        $this->reviewQueue()->bookConfirmationResend($candidateId, $userId, $actor, $reviewer, $requestedAt, $cooldownSeconds);
        $row = $this->row($this->database->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ', c.id AS candidate_id, c.' . str_replace(', ', ', c.', self::CANDIDATE_COLUMNS)
            . ' FROM ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' INNER JOIN ' . $this->table('adct_pi_inbound_messages') . ' m ON m.id = c.message_id'
            . ' WHERE c.id = %d LIMIT 1',
            $candidateId
        ), 'The event to resend could not be read.') ?? throw new RuntimeException('The event to resend no longer exists.');
        if ($this->json($row['fields'] ?? null) === []) {
            throw new DomainException('This event has no saved details to send yet.');
        }

        return $this->batch($row, [$this->candidate(['id' => $row['candidate_id'] ?? null] + $row)], partial: true);
    }

    /**
     * A batch of the message's undecided drafts (or just $candidateId among them), for a reminder or a
     * reply's fresh preview; null when nothing is left to confirm. $threadTo replaces the threading target.
     */
    public function draftBatch(int $messageId, ?int $candidateId = null, ?string $threadTo = null): ?ConfirmationBatch
    {
        $message = $this->row($this->database->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ' . $this->table('adct_pi_inbound_messages') . ' m WHERE m.id = %d LIMIT 1',
            $messageId
        ), 'The confirmation message could not be read.');
        $rows = $message === null ? [] : $this->rows($this->database->prepare(
            'SELECT id, ' . self::CANDIDATE_COLUMNS . ' FROM ' . $this->table('adct_pi_event_candidates')
            . ' WHERE message_id = %d AND status = %s' . ($candidateId === null ? '' : ' AND id = %d')
            . ' ORDER BY block_index ASC, id ASC',
            ...[$messageId, 'draft', ...($candidateId === null ? [] : [$candidateId])]
        ), 'The event candidates for a confirmation could not be read.');
        if ($rows === []) {
            return null;
        }
        $batch = $this->batch((array) $message, array_map($this->candidate(...), $rows), partial: $candidateId !== null);

        return $threadTo === null ? $batch : new ConfirmationBatch(
            $batch->messageId,
            $batch->sourceId,
            $batch->senderEmail,
            $batch->senderName,
            $batch->subject,
            $batch->receivedAt,
            $batch->replyToEmail,
            $batch->senderTrust,
            $batch->replyToTrust,
            $batch->automatedOrList,
            $threadTo,
            $batch->candidates,
            partial: $batch->partial
        );
    }

    public function lastResentAt(int $candidateId): ?DateTimeImmutable
    {
        return $this->reviewQueue()->lastConfirmationResentAt($candidateId);
    }

    /**
     * @param array<string, mixed> $message
     * @param list<ConfirmationCandidate> $candidates
     * @param bool $required whether missing headers empty the batch (the automatic preview) or fail (a resend
     *        sends unthreaded when no file was kept, but refuses one it cannot read)
     */
    private function batch(array $message, array $candidates, ?ConfirmationReason $empty = null, bool $required = false, bool $partial = false): ConfirmationBatch
    {
        $sender = $this->string($message['sender_email'] ?? null);
        $rawPath = $this->string($message['raw_path'] ?? null);
        $automated = $this->bool($message['is_auto_reply'] ?? null);
        $headers = null;
        if ($empty === null) {
            try {
                if ($rawPath === null && $required) {
                    throw new PermanentInboundHeaderReadException('The inbound message has no stored raw file path.');
                }
                $headers = $rawPath === null ? null : $this->headerParser->parse($this->headerStorage->readHeaderBlock($rawPath), $sender);
            } catch (PermanentInboundHeaderReadException | InvalidInboundHeaderBlockException $failure) {
                if (! $required) {
                    throw new RuntimeException('The stored message headers could not be read.', 0, $failure);
                }
                [$empty, $candidates] = [ConfirmationReason::RAW_MESSAGE_UNAVAILABLE, []];
            }
        }
        $replyTo = $headers?->replyToEmail;

        return new ConfirmationBatch(
            $this->int($message['id'] ?? null),
            $this->int($message['source_id'] ?? null),
            $sender,
            $this->string($message['sender_name'] ?? null),
            $this->string($message['subject'] ?? null) ?? '',
            $this->date($message['received_at'] ?? null),
            $replyTo,
            $empty === null ? $this->trust($sender) : SenderTrust::UNKNOWN,
            $empty === null ? $this->trust($replyTo) : SenderTrust::UNKNOWN,
            $automated || ($headers?->automatedAssessment->blocksConfirmation() ?? false),
            $headers?->messageId,
            $candidates,
            $empty,
            $partial
        );
    }

    /** @param array<string, mixed> $row */
    private function candidate(array $row): ConfirmationCandidate
    {
        $fields = $this->json($row['fields'] ?? null);
        $notes = $this->json($row['notes'] ?? null);
        $confidence = $row['confidence'] ?? null;
        if (! array_is_list($notes) || ! is_numeric($confidence)) {
            throw new RuntimeException('A stored event candidate has invalid review notes or confidence.');
        }
        $title = null;
        if (($row['match_event_id'] ?? null) !== null) {
            $posts = $this->table('posts');
            $title = $this->row($this->database->prepare(
                "SELECT post_title FROM {$posts} WHERE ID = %d AND post_type = %s AND post_status = %s",
                $this->int($row['match_event_id']),
                'adct_event',
                'publish'
            ), '')['post_title'] ?? null;
            if (! is_string($title)) {
                throw new RuntimeException('The matched event title could not be read for the preview.');
            }
        }

        return new ConfirmationCandidate(
            $this->int($row['id'] ?? null),
            $fields,
            $this->json($row['recurrence'] ?? null),
            (float) $confidence,
            $notes,
            (string) ($row['match_kind'] ?? 'new'),
            $title,
            is_array($fields['field_confidence'] ?? null) ? $fields['field_confidence'] : []
        );
    }

    private function trust(?string $email): string
    {
        if ($email === null) {
            return SenderTrust::UNKNOWN;
        }
        $normalized = strtolower(trim($email));

        return SenderLookup::fromRows($normalized, $this->contacts->findByEmail($normalized))->trust;
    }

    private function reviewQueue(): ReviewQueueRepository
    {
        return ($this->reviewQueue ?? throw new LogicException('Resending a confirmation needs the review queue.'))();
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        try {
            $decoded = is_string($value) ? json_decode($value, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $failure) {
            throw new RuntimeException('A stored event candidate has invalid JSON.', 0, $failure);
        }

        return is_array($decoded) ? $decoded : throw new RuntimeException('A stored event candidate has invalid JSON.');
    }

    private function int(mixed $value): int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return (is_int($value) || is_string($value)) && is_int($int)
            ? $int
            : throw new RuntimeException('A stored confirmation preview has an invalid ID.');
    }

    private function date(mixed $value): DateTimeImmutable
    {
        try {
            $date = is_string($value) && trim($value) !== '' ? new DateTimeImmutable($value, $this->timezone) : null;
        } catch (Exception $failure) {
            $date = null;
        }

        return $date ?? throw new RuntimeException('A stored confirmation preview has an invalid received timestamp.', 0, $failure ?? null);
    }

    private function bool(mixed $value): bool
    {
        return match ($value) {
            null, false, 0, '0', '' => false,
            true, 1, '1' => true,
            default => throw new RuntimeException('A stored confirmation preview has an invalid automated message marker.'),
        };
    }

    private function string(mixed $value): ?string
    {
        return $value === null || is_string($value)
            ? $value
            : throw new RuntimeException('A stored confirmation preview has an invalid text value.');
    }

    /** @return array<string, mixed>|null */
    private function row(string $query, string $error): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($query);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException($error !== '' ? $error : 'A confirmation database read failed.');
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $query, string $error): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException($error !== '' ? $error : 'A confirmation database read failed.');
        }

        return array_values($rows);
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The WordPress database prefix cannot be used for confirmation queries.');
        }

        return '`' . $prefix . $suffix . '`';
    }
}
