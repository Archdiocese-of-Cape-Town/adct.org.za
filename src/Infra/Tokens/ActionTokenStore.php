<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** The adct_pi_action_tokens table; consume() is the conditional UPDATE that makes a token single-use. Not final: unit tests subclass it with fakes. */
class ActionTokenStore
{
    public function __construct(private DatabaseConnection $database)
    {
    }

    public function create(ActionTokenRecord $record): void
    {
        $table = $this->tableName();
        $now = self::formatUtc($record->createdAt);
        $query = $this->database->prepare(
            "INSERT INTO {$table} "
            . '(token_hash, purpose, subject_type, subject_id, email, expires_at, used_at, created_ip, created_at, updated_at) '
            . 'VALUES (%s, %s, %s, %d, %s, %s, NULL, NULL, %s, %s)',
            $record->tokenHash,
            $record->binding->purpose->value,
            $record->binding->subjectType,
            $record->binding->subjectId,
            $record->binding->email,
            self::formatUtc($record->expiresAt),
            $now,
            $now
        );

        $this->database->clearLastError();
        $result = $this->database->query($query);

        if ($result === false || $result < 1 || $this->database->lastError() !== '') {
            throw new RuntimeException('The action token could not be stored.');
        }
    }

    public function findByHash(string $tokenHash): ?ActionTokenRecord
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $tokenHash) !== 1) {
            throw new RuntimeException('The action token lookup is invalid.');
        }

        $table = $this->tableName();
        $query = $this->database->prepare(
            "SELECT token_hash, purpose, subject_type, subject_id, email, expires_at, used_at, created_at "
            . "FROM {$table} WHERE token_hash = %s LIMIT 1",
            $tokenHash
        );
        $this->database->clearLastError();
        $row = $this->database->getRow($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The action token could not be read.');
        }

        return $row === null ? null : $this->recordFromRow($row);
    }

    public function consume(string $tokenHash, ActionTokenBinding $binding, DateTimeImmutable $now): bool
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $tokenHash) !== 1) {
            return false;
        }

        $timestamp = self::formatUtc($now);
        $table = $this->tableName();
        $query = $this->database->prepare(
            "UPDATE {$table} SET used_at = %s, updated_at = %s "
            . 'WHERE token_hash = %s AND purpose = %s AND subject_type = %s '
            . 'AND subject_id = %d AND email = %s AND used_at IS NULL AND expires_at > %s',
            $timestamp,
            $timestamp,
            $tokenHash,
            $binding->purpose->value,
            $binding->subjectType,
            $binding->subjectId,
            $binding->email,
            $timestamp
        );
        $this->database->clearLastError();
        $result = $this->database->query($query);

        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The action token could not be consumed.');
        }

        return $result === 1;
    }

    /**
     * Ends every unused, unexpired token for these subjects by moving its expiry to now, so the link reads as
     * expired. Returns how many were revoked.
     *
     * @param list<ActionTokenPurpose> $purposes
     * @param list<int> $subjectIds
     */
    public function revoke(array $purposes, string $subjectType, array $subjectIds, DateTimeImmutable $now): int
    {
        $subjectIds = array_values(array_unique(array_filter($subjectIds, static fn (mixed $id): bool => is_int($id) && $id > 0)));
        if ($purposes === [] || $subjectIds === [] || preg_match('/\A[a-z_]{1,32}\z/D', $subjectType) !== 1) {
            return 0;
        }
        $timestamp = self::formatUtc($now);
        $query = $this->database->prepare(
            "UPDATE {$this->tableName()} SET expires_at = %s, updated_at = %s WHERE purpose IN ("
            . implode(', ', array_fill(0, count($purposes), '%s')) . ') AND subject_type = %s AND subject_id IN ('
            . implode(', ', array_fill(0, count($subjectIds), '%d')) . ') AND used_at IS NULL AND expires_at > %s',
            $timestamp,
            $timestamp,
            ...array_map(static fn (ActionTokenPurpose $purpose): string => $purpose->value, $purposes),
            ...[$subjectType, ...$subjectIds, $timestamp]
        );
        $this->database->clearLastError();
        $result = $this->database->query($query);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The action tokens could not be revoked.');
        }

        return $result;
    }

    private function recordFromRow(array $row): ActionTokenRecord
    {
        $purpose = ActionTokenPurpose::tryFrom((string) ($row['purpose'] ?? ''));
        $subjectId = filter_var($row['subject_id'] ?? null, FILTER_VALIDATE_INT);

        if ($purpose === null || ! is_int($subjectId) || ! is_string($row['token_hash'] ?? null)
            || ! is_string($row['subject_type'] ?? null) || ! is_string($row['email'] ?? null)
        ) {
            throw new RuntimeException('The stored action token is invalid.');
        }

        try {
            $binding = new ActionTokenBinding($purpose, $row['subject_type'], $subjectId, $row['email']);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('The stored action token is invalid.');
        }

        return new ActionTokenRecord(
            $row['token_hash'],
            $binding,
            self::parseUtc($row['expires_at'] ?? null),
            ($row['used_at'] ?? null) === null ? null : self::parseUtc($row['used_at']),
            self::parseUtc($row['created_at'] ?? null)
        );
    }

    private function tableName(): string
    {
        $prefix = $this->database->prefix();

        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The WordPress database prefix is invalid.');
        }

        return '`' . $prefix . 'adct_pi_action_tokens`';
    }

    private static function formatUtc(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Strict: the value must round-trip, so overflowing dates such as 02-30 are refused. */
    private static function parseUtc(mixed $value): DateTimeImmutable
    {
        $dateTime = is_string($value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'))
            : false;

        if ($dateTime === false || $dateTime->format('Y-m-d H:i:s') !== $value) {
            throw new RuntimeException('The stored action token timestamp is invalid.');
        }

        return $dateTime;
    }
}
