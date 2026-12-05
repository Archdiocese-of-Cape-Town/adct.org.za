<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use JsonException;
use UnexpectedValueException;

final readonly class MailboxCheckpoint
{
    public const MAX_UID = 4294967295;
    private const MAX_ERROR_LENGTH = 120;

    /**
     * @param array<int, array{attempts: int, error: string}> $messageFailures
     *        Read attempts per UID above lastUid that have not yet succeeded.
     */
    public function __construct(
        public int $uidValidity,
        public int $lastUid,
        public bool $scanComplete = false,
        public array $messageFailures = []
    ) {
        if ($uidValidity < 1 || $uidValidity > self::MAX_UID) {
            throw new UnexpectedValueException('A mailbox checkpoint needs a valid UIDVALIDITY value.');
        }

        if ($lastUid < 0 || $lastUid > self::MAX_UID) {
            throw new UnexpectedValueException('A mailbox checkpoint needs a valid last UID.');
        }

        foreach ($messageFailures as $uid => $failure) {
            if (
                ! is_int($uid)
                || $uid <= $lastUid
                || $uid > self::MAX_UID
                || ! is_array($failure)
                || ! is_int($failure['attempts'] ?? null)
                || $failure['attempts'] < 1
                || ! is_string($failure['error'] ?? null)
                || count($failure) !== 2
            ) {
                throw new UnexpectedValueException('A mailbox checkpoint has an invalid message failure.');
            }
        }
    }

    public static function fromJson(?string $json): ?self
    {
        if ($json === null || $json === '') {
            return null;
        }

        try {
            $values = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new UnexpectedValueException('The stored mailbox checkpoint is not valid JSON.', 0, $failure);
        }

        if (
            ! is_array($values)
            || ! isset($values['uidvalidity'], $values['last_uid'])
            || ! is_int($values['uidvalidity'])
            || ! is_int($values['last_uid'])
            || (array_key_exists('scan_complete', $values) && ! is_bool($values['scan_complete']))
            || (array_key_exists('message_failures', $values) && ! is_array($values['message_failures']))
        ) {
            throw new UnexpectedValueException('The stored mailbox checkpoint has an invalid shape.');
        }

        $failures = [];

        foreach ($values['message_failures'] ?? [] as $uid => $failure) {
            if (preg_match('/\A[1-9]\d*\z/D', (string) $uid) !== 1) {
                throw new UnexpectedValueException('The stored mailbox checkpoint has an invalid message failure.');
            }

            $failures[(int) $uid] = $failure;
        }

        return new self(
            $values['uidvalidity'],
            $values['last_uid'],
            $values['scan_complete'] ?? false,
            $failures
        );
    }

    /** How many times reading this UID has been started without succeeding. */
    public function failedAttempts(int $uid): int
    {
        return $this->messageFailures[$uid]['attempts'] ?? 0;
    }

    public function lastFailure(int $uid): ?string
    {
        return $this->messageFailures[$uid]['error'] ?? null;
    }

    /** Counts a new attempt at a UID; saved before the read so a fatal error still counts. */
    public function withAttemptStarted(int $uid, string $error): self
    {
        $failures = $this->messageFailures;
        $failures[$uid] = ['attempts' => $this->failedAttempts($uid) + 1, 'error' => $this->safeError($error)];

        return new self($this->uidValidity, $this->lastUid, $this->scanComplete, $failures);
    }

    /** Replaces the reason for the current attempt without counting another one. */
    public function withFailureReason(int $uid, string $error): self
    {
        if (! isset($this->messageFailures[$uid])) {
            return $this->withAttemptStarted($uid, $error);
        }

        $failures = $this->messageFailures;
        $failures[$uid]['error'] = $this->safeError($error);

        return new self($this->uidValidity, $this->lastUid, $this->scanComplete, $failures);
    }

    /** Puts back this UID's failure record from an earlier checkpoint, undoing an attempt that was not the message's fault. */
    public function withFailureFrom(int $uid, self $earlier): self
    {
        $failures = $this->messageFailures;
        unset($failures[$uid]);

        if (isset($earlier->messageFailures[$uid]) && $uid > $this->lastUid) {
            $failures[$uid] = $earlier->messageFailures[$uid];
        }

        return new self($this->uidValidity, $this->lastUid, $this->scanComplete, $failures);
    }

    public function withoutFailure(int $uid): self
    {
        if (! isset($this->messageFailures[$uid])) {
            return $this;
        }

        $failures = $this->messageFailures;
        unset($failures[$uid]);

        return new self($this->uidValidity, $this->lastUid, $this->scanComplete, $failures);
    }

    public function forUidValidity(int $uidValidity): self
    {
        if ($uidValidity === $this->uidValidity) {
            return $this;
        }

        return new self($uidValidity, 0);
    }

    public function advanceTo(int $uid): self
    {
        if ($uid < 1 || $uid > self::MAX_UID) {
            throw new UnexpectedValueException('A mailbox checkpoint can only advance to a valid UID.');
        }

        if ($uid <= $this->lastUid) {
            return $this;
        }

        return new self(
            $this->uidValidity,
            $uid,
            false,
            array_filter($this->messageFailures, static fn (int $failedUid): bool => $failedUid > $uid, ARRAY_FILTER_USE_KEY)
        );
    }

    public function beginScan(): self
    {
        if (! $this->scanComplete) {
            return $this;
        }

        return new self($this->uidValidity, $this->lastUid, false, $this->messageFailures);
    }

    public function completeScan(): self
    {
        if ($this->scanComplete) {
            return $this;
        }

        return new self($this->uidValidity, $this->lastUid, true, $this->messageFailures);
    }

    public function toJson(): string
    {
        $values = [
            'uidvalidity' => $this->uidValidity,
            'last_uid' => $this->lastUid,
            'scan_complete' => $this->scanComplete,
        ];

        if ($this->messageFailures !== []) {
            $failures = $this->messageFailures;
            ksort($failures);
            $values['message_failures'] = (object) $failures;
        }

        try {
            return json_encode($values, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new UnexpectedValueException('The mailbox checkpoint could not be encoded.', 0, $failure);
        }
    }

    private function safeError(string $error): string
    {
        $error = trim(preg_replace('/[^\x20-\x7E]+/', ' ', $error) ?? '');

        return substr($error === '' ? 'Unknown failure' : $error, 0, self::MAX_ERROR_LENGTH);
    }
}
