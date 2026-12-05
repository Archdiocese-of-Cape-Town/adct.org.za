<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\WordPress\Database\Repository\AbstractRepository;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Mailbox settings plus each mailbox source's polling state (checkpoint and health),
 * which live on the sources table. Not final: tests replace it with small in-memory fakes.
 */
class MailboxRepository extends AbstractRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_mailboxes';

    protected const FIELD_FORMATS = [
        'source_id' => '%d',
        'label' => '%s',
        'host' => '%s',
        'port' => '%d',
        'encryption' => '%s',
        'username' => '%s',
        'inbox_folder' => '%s',
        'processed_folder' => '%s',
        'max_message_size_bytes' => '%d',
        'active' => '%d',
        'created_at' => '%s',
        'updated_at' => '%s',
    ];

    public function findMailboxById(int $mailboxId): ?MailboxSettings
    {
        if ($mailboxId < 1) {
            return null;
        }

        $row = $this->fetchRow($this->database->prepare(
            'SELECT * FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1',
            $mailboxId
        ));

        return $row === null ? null : $this->mapMailbox($row);
    }

    public function findMailboxBySourceId(int $sourceId): ?MailboxSettings
    {
        if ($sourceId < 1) {
            throw new InvalidArgumentException('A source ID must be positive.');
        }

        $row = $this->fetchRow($this->database->prepare(
            'SELECT * FROM ' . $this->tableName() . ' WHERE source_id = %d LIMIT 1',
            $sourceId
        ));

        return $row === null ? null : $this->mapMailbox($row);
    }

    /**
     * @return list<MailboxSettings>
     */
    public function findAllMailboxes(): array
    {
        $rows = $this->fetchRows(
            'SELECT * FROM ' . $this->tableName() . ' ORDER BY label ASC, id ASC'
        );

        return array_map(fn (array $row): MailboxSettings => $this->mapMailbox($row), $rows);
    }

    /** @return list<MailboxSettings> */
    public function findActiveMailboxes(): array
    {
        $sources = $this->database->prefix() . 'adct_pi_sources';
        $rows = $this->fetchRows(
            'SELECT m.*, s.poll_interval_minutes AS source_poll_interval_minutes, '
            . 's.last_checked_at AS source_last_checked_at, '
            . 's.consecutive_failures AS source_consecutive_failures '
            . 'FROM ' . $this->tableName() . " m INNER JOIN {$sources} s ON s.id = m.source_id "
            . 'WHERE m.active = 1 AND s.type = \'email\' AND s.parish_id IS NULL AND s.status = \'active\' '
            . 'ORDER BY m.id ASC'
        );

        return array_map(fn (array $row): MailboxSettings => $this->mapMailbox($row), $rows);
    }

    public function saveMailbox(MailboxSettings $settings, string $timestamp): MailboxSettings
    {
        if ($settings->sourceId < 1) {
            throw new InvalidArgumentException('A mailbox must be linked to a source before it is saved.');
        }

        if ($settings->id > 0) {
            $current = $this->findMailboxById($settings->id);

            if ($current === null) {
                throw new DomainException('The mailbox could not be found.');
            }

            $linkedMailbox = $this->findMailboxBySourceId($settings->sourceId);

            if ($linkedMailbox !== null && $linkedMailbox->id !== $settings->id) {
                throw new DomainException('This source is already linked to another mailbox.');
            }

            $this->update($settings->id, $this->values($settings, $timestamp));
            $mailboxId = $settings->id;
        } else {
            if ($this->findMailboxBySourceId($settings->sourceId) !== null) {
                throw new DomainException('This source is already linked to a mailbox.');
            }

            $values = $this->values($settings, $timestamp);
            $values['created_at'] = $timestamp;
            $mailboxId = $this->insert($values);
        }

        $saved = $this->findMailboxById($mailboxId);

        if ($saved === null) {
            throw new RuntimeException('The saved mailbox settings could not be read back.');
        }

        return $saved;
    }

    public function findCheckpoint(int $sourceId): ?MailboxCheckpoint
    {
        $row = $this->fetchRow($this->database->prepare(
            'SELECT checkpoint FROM ' . $this->sourcesTable() . ' WHERE id = %d LIMIT 1',
            $this->sourceId($sourceId)
        ));

        if ($row === null) {
            throw new DomainException('The source could not be found for a checkpoint read.');
        }

        return MailboxCheckpoint::fromJson(self::nullableString($row['checkpoint'] ?? null));
    }

    public function saveCheckpoint(int $sourceId, MailboxCheckpoint $checkpoint, string $timestamp): void
    {
        $this->database->clearLastError();
        $result = $this->database->query($this->database->prepare(
            'UPDATE ' . $this->sourcesTable() . ' SET checkpoint = %s, updated_at = %s WHERE id = %d',
            $checkpoint->toJson(),
            $timestamp,
            $this->sourceId($sourceId)
        ));

        if ($result === false) {
            throw new RuntimeException(
                'The mailbox checkpoint could not be saved: ' . $this->database->lastError()
            );
        }

        if ($result === 0 && $this->fetchRow($this->database->prepare(
            'SELECT id FROM ' . $this->sourcesTable() . ' WHERE id = %d LIMIT 1',
            $sourceId
        )) === null) {
            throw new DomainException('The source could not be found for a checkpoint update.');
        }
    }

    public function findHealth(int $sourceId): ?SourceHealthState
    {
        $row = $this->fetchRow($this->database->prepare(
            'SELECT status, last_checked_at, last_success_at, last_item_at, consecutive_failures, last_error '
            . 'FROM ' . $this->sourcesTable() . ' WHERE id = %d LIMIT 1',
            $this->sourceId($sourceId)
        ));

        if ($row === null) {
            return null;
        }

        try {
            return new SourceHealthState(
                (string) ($row['status'] ?? ''),
                self::nullableString($row['last_checked_at'] ?? null),
                self::nullableString($row['last_success_at'] ?? null),
                self::nullableString($row['last_item_at'] ?? null),
                (int) ($row['consecutive_failures'] ?? 0),
                self::nullableString($row['last_error'] ?? null)
            );
        } catch (InvalidArgumentException $failure) {
            throw new RuntimeException('A stored source has invalid health data.', 0, $failure);
        }
    }

    /** Compare-and-set: false when another run changed the health first. */
    public function saveHealthIfUnchanged(
        int $sourceId,
        SourceHealthState $expected,
        SourceHealthState $replacement,
        string $updatedAt
    ): bool {
        $this->sourceId($sourceId);
        $arguments = [$replacement->status];
        $lastChecked = self::nullablePlaceholder($replacement->lastCheckedAt, $arguments);
        $lastSuccess = self::nullablePlaceholder($replacement->lastSuccessAt, $arguments);
        $lastItem = self::nullablePlaceholder($replacement->lastItemAt, $arguments);
        $arguments[] = $replacement->consecutiveFailures;
        $lastError = self::nullablePlaceholder($replacement->lastError, $arguments);
        $arguments[] = $updatedAt;
        $conditions = ['id = %d', 'status = %s', 'consecutive_failures = %d'];
        $whereArguments = [$sourceId, $expected->status, $expected->consecutiveFailures];
        $conditions[] = self::nullableCondition('last_checked_at', $expected->lastCheckedAt, $whereArguments);
        $conditions[] = self::nullableCondition('last_success_at', $expected->lastSuccessAt, $whereArguments);
        $conditions[] = self::nullableCondition('last_item_at', $expected->lastItemAt, $whereArguments);
        $conditions[] = self::nullableCondition('last_error', $expected->lastError, $whereArguments);
        array_push($arguments, ...$whereArguments);
        $query = 'UPDATE ' . $this->sourcesTable() . " SET status = %s, last_checked_at = {$lastChecked}, "
            . "last_success_at = {$lastSuccess}, last_item_at = {$lastItem}, "
            . "consecutive_failures = %d, last_error = {$lastError}, updated_at = %s "
            . 'WHERE ' . implode(' AND ', $conditions);
        $this->database->clearLastError();
        $result = $this->database->query($this->database->prepare($query, ...$arguments));

        if ($result === false) {
            throw new RuntimeException(
                'The source health could not be saved: ' . $this->database->lastError()
            );
        }

        return $result > 0;
    }

    private function sourcesTable(): string
    {
        return $this->database->prefix() . 'adct_pi_sources';
    }

    private function sourceId(int $sourceId): int
    {
        if ($sourceId < 1) {
            throw new InvalidArgumentException('A source ID must be positive.');
        }

        return $sourceId;
    }

    /** @param list<scalar> $arguments */
    private static function nullablePlaceholder(?string $value, array &$arguments): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $arguments[] = $value;

        return '%s';
    }

    /** @param list<scalar> $arguments */
    private static function nullableCondition(string $column, ?string $value, array &$arguments): string
    {
        if ($value === null) {
            return $column . ' IS NULL';
        }

        $arguments[] = $value;

        return $column . ' = %s';
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null || (string) $value === '' ? null : (string) $value;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function values(MailboxSettings $settings, string $timestamp): array
    {
        return [
            'source_id' => $settings->sourceId,
            'label' => $settings->label,
            'host' => $settings->host,
            'port' => $settings->port,
            'encryption' => $settings->encryption->value,
            'username' => $settings->username,
            'inbox_folder' => $settings->inboxFolder,
            'processed_folder' => $settings->processedFolder,
            'max_message_size_bytes' => $settings->maxMessageSizeBytes,
            'active' => $settings->active ? 1 : 0,
            'updated_at' => $timestamp,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapMailbox(array $row): MailboxSettings
    {
        $mailboxId = (int) ($row['id'] ?? 0);
        $sourceId = (int) ($row['source_id'] ?? 0);
        $storedSizeBytes = (int) ($row['max_message_size_bytes'] ?? 0);
        $bytesPerMegabyte = 1024 * 1024;

        if (
            $mailboxId < 1
            || $sourceId < 1
            || $storedSizeBytes < 1
            || $storedSizeBytes % $bytesPerMegabyte !== 0
        ) {
            throw new RuntimeException('A stored mailbox has invalid IDs or message-size settings.');
        }

        $encryption = MailboxEncryption::tryFrom((string) ($row['encryption'] ?? ''));

        if ($encryption === null || $encryption === MailboxEncryption::NONE) {
            throw new RuntimeException('A stored mailbox has an unsupported encryption setting.');
        }

        try {
            $settings = (new MailboxSettingsValidator())->validate([
                'label' => (string) ($row['label'] ?? ''),
                'host' => (string) ($row['host'] ?? ''),
                'port' => (string) ($row['port'] ?? ''),
                'encryption' => $encryption->value,
                'username' => (string) ($row['username'] ?? ''),
                'inbox_folder' => (string) ($row['inbox_folder'] ?? ''),
                'processed_folder' => (string) ($row['processed_folder'] ?? ''),
                'max_message_size_mb' => (string) intdiv($storedSizeBytes, $bytesPerMegabyte),
                'active' => (int) ($row['active'] ?? 1),
            ], $mailboxId, $sourceId);

            $lastCheckedAt = $row['source_last_checked_at'] ?? null;

            if ($lastCheckedAt !== null && ! is_string($lastCheckedAt)) {
                throw new RuntimeException('A stored source last-checked timestamp is invalid.');
            }

            $failures = array_key_exists('source_consecutive_failures', $row)
                ? $row['source_consecutive_failures']
                : 0;

            return $settings->withSourcePollingState(
                $this->nullableSourceInteger(
                    $row['source_poll_interval_minutes'] ?? null,
                    'poll interval'
                ),
                $lastCheckedAt,
                $this->sourceInteger($failures, 'failure count')
            );
        } catch (InvalidArgumentException $failure) {
            throw new RuntimeException('A stored mailbox has invalid settings.', 0, $failure);
        }
    }

    private function nullableSourceInteger(mixed $value, string $field): ?int
    {
        return $value === null ? null : $this->sourceInteger($value, $field);
    }

    private function sourceInteger(mixed $value, string $field): int
    {
        if (
            (! is_int($value) && ! is_string($value))
            || preg_match('/\A\d+\z/D', (string) $value) !== 1
        ) {
            throw new RuntimeException('A stored source ' . $field . ' is invalid.');
        }

        return (int) $value;
    }
}
