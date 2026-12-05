<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * One expiring lock row per job in the options table. A free lock is taken by an INSERT that must
 * affect one row; an expired one only by an UPDATE that still matches the exact value it read.
 */
final class JobLock
{
    private const OPTION_PREFIX = 'adct_pi_job_lock_';
    private const MAX_ACQUIRE_ATTEMPTS = 3;

    public function __construct(private readonly DatabaseConnectionInterface $database)
    {
    }

    public function acquire(string $jobId, DateTimeImmutable $now, int $expiresInSeconds): ?string
    {
        if ($expiresInSeconds < 1) {
            throw new InvalidArgumentException('A job lock expiry must be positive.');
        }

        $optionName = $this->optionName($jobId);

        for ($attempt = 0; $attempt < self::MAX_ACQUIRE_ATTEMPTS; ++$attempt) {
            $token = bin2hex(random_bytes(32));
            $newValue = json_encode([
                'token' => $token,
                'expires_at' => $now->getTimestamp() + $expiresInSeconds,
            ], JSON_THROW_ON_ERROR);

            // IGNORE turns the duplicate-key case into "0 rows" instead of a logged database error.
            if ($this->write(
                "INSERT IGNORE INTO {$this->table()} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $optionName,
                $newValue
            )) {
                return $token;
            }

            $existingValue = $this->read($optionName);

            if ($existingValue === null) {
                continue;
            }

            $existingLock = $this->decodeLock($existingValue);

            if ($existingLock !== null && $existingLock['expires_at'] > $now->getTimestamp()) {
                return null;
            }

            if ($this->write(
                "UPDATE {$this->table()} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $newValue,
                $optionName,
                $existingValue
            )) {
                return $token;
            }
        }

        throw new RuntimeException('Unable to acquire an expired job lock after repeated attempts.');
    }

    public function isHeldBy(string $jobId, string $token, DateTimeImmutable $now): bool
    {
        $lock = $this->currentLock($this->optionName($jobId));

        return $lock !== null
            && $lock['expires_at'] > $now->getTimestamp()
            && hash_equals($lock['token'], $token);
    }

    public function release(string $jobId, string $token): bool
    {
        $optionName = $this->optionName($jobId);
        $value = $this->read($optionName);
        $lock = $value === null ? null : $this->decodeLock($value);

        if ($lock === null || ! hash_equals($lock['token'], $token)) {
            return false;
        }

        return $this->write(
            "DELETE FROM {$this->table()} WHERE option_name = %s AND option_value = %s",
            $optionName,
            $value
        );
    }

    private function optionName(string $jobId): string
    {
        return self::OPTION_PREFIX . Job::assertValidId($jobId);
    }

    private function table(): string
    {
        $prefix = $this->database->prefix();

        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The WordPress database prefix is invalid.');
        }

        return '`' . $prefix . 'options`';
    }

    /** @return array{token: string, expires_at: int}|null */
    private function currentLock(string $optionName): ?array
    {
        $value = $this->read($optionName);

        return $value === null ? null : $this->decodeLock($value);
    }

    /** @return array{token: string, expires_at: int}|null */
    private function decodeLock(string $value): ?array
    {
        try {
            $lock = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (
            ! is_array($lock)
            || ! is_string($lock['token'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $lock['token']) !== 1
            || ! is_int($lock['expires_at'] ?? null)
        ) {
            return null;
        }

        return ['token' => $lock['token'], 'expires_at' => $lock['expires_at']];
    }

    private function read(string $optionName): ?string
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($this->database->prepare(
            "SELECT option_value FROM {$this->table()} WHERE option_name = %s LIMIT 1",
            $optionName
        ));
        $this->throwOnDatabaseError();

        if ($row === null) {
            return null;
        }

        if (! is_string($row['option_value'] ?? null)) {
            throw new RuntimeException('A stored job lock has an invalid value.');
        }

        return $row['option_value'];
    }

    /** True when the statement changed exactly one row. */
    private function write(string $query, string ...$arguments): bool
    {
        $this->database->clearLastError();
        $affected = $this->database->query($this->database->prepare($query, ...$arguments));
        $this->throwOnDatabaseError();

        if (! is_int($affected)) {
            throw new RuntimeException('The job lock could not be written to the WordPress database.');
        }

        return $affected === 1;
    }

    private function throwOnDatabaseError(): void
    {
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The job lock could not be read or updated in the WordPress database.');
        }
    }
}
