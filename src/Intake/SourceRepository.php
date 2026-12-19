<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Database\AbstractRepository;
use Closure;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Parish and archdiocese-wide sources. A parish has at most one official source, mirrored in parishes.official_source_id. */
final class SourceRepository extends AbstractRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_sources';

    protected const FIELD_FORMATS = [
        'parish_id' => '%d', 'type' => '%s', 'identifier' => '%s', 'role' => '%s', 'status' => '%s', 'trusted' => '%d',
        'poll_interval_minutes' => '%d', 'checkpoint' => '%s', 'last_checked_at' => '%s', 'last_success_at' => '%s',
        'last_item_at' => '%s', 'consecutive_failures' => '%d', 'last_error' => '%s', 'created_at' => '%s', 'updated_at' => '%s',
    ];

    public function __construct(DatabaseConnection $database, private ClockInterface $clock = new SystemClock())
    {
        parent::__construct($database);
    }

    public function findSource(int $sourceId): ?Source
    {
        if ($sourceId < 1) {
            return null;
        }
        $row = $this->fetchRow($this->database->prepare('SELECT * FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1', $sourceId));

        return $row === null ? null : self::source($row);
    }

    public function findGlobalEmailSource(string $email): ?Source
    {
        $row = $this->fetchRow($this->database->prepare(
            'SELECT * FROM ' . $this->tableName() . ' WHERE parish_id IS NULL AND type = %s AND identifier = %s ORDER BY id ASC LIMIT 1',
            SourceType::EMAIL,
            SourceType::normalizeIdentifier(SourceType::EMAIL, $email)
        ));

        return $row === null ? null : self::source($row);
    }

    /** @return list<Source> the official source first */
    public function findForParish(int $parishId): array
    {
        self::assertParish($parishId);
        $rows = $this->fetchRows($this->database->prepare(
            'SELECT * FROM ' . $this->tableName() . ' WHERE parish_id = %d '
            . "ORDER BY CASE WHEN role = 'official' THEN 0 ELSE 1 END, type ASC, id ASC",
            $parishId
        ));

        return array_map(self::source(...), $rows);
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function findForAdmin(array $filters, int $limit, int $offset): array
    {
        [$where, $arguments] = $this->adminWhere($filters);
        $arguments[] = max(1, min(100, $limit));
        $arguments[] = max(0, $offset);

        return $this->fetchRows($this->database->prepare(
            'SELECT s.*, p.name AS parish_name, p.slug AS parish_slug FROM ' . $this->adminFrom() . $where
            . ' ORDER BY (s.parish_id IS NULL) DESC, p.name ASC, s.type ASC, s.identifier ASC, s.id ASC LIMIT %d OFFSET %d',
            ...$arguments
        ));
    }

    /** @param array<string, mixed> $filters */
    public function countForAdmin(array $filters): int
    {
        [$where, $arguments] = $this->adminWhere($filters);
        $query = 'SELECT COUNT(*) AS total FROM ' . $this->adminFrom() . $where;

        return (int) ($this->fetchRow($arguments === [] ? $query : $this->database->prepare($query, ...$arguments))['total'] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    public function findHealthFailureCounts(): array
    {
        return $this->fetchRows('SELECT id, consecutive_failures FROM ' . $this->tableName() . ' ORDER BY id ASC');
    }

    /**
     * ADR 0031, 0033: calendar, PDF and web feed sources due a poll after $afterId, oldest ID first. Paused and
     * disabled sources are skipped; unreliable ones are still tried so they can recover. Facebook and WhatsApp
     * sources are never selected: their adapters are disabled. Only IDs, so the job loads each one where a
     * row that no longer loads is recorded as that source's failure.
     *
     * @return list<int>
     */
    public function findDueFeedIds(int $afterId, int $limit): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $rows = $this->fetchRows($this->database->prepare(
            'SELECT id FROM ' . $this->tableName() . ' WHERE id > %d AND type IN (%s, %s, %s) AND status IN (%s, %s)'
            . ' AND (last_checked_at IS NULL OR last_checked_at <= DATE_SUB(%s, INTERVAL COALESCE(poll_interval_minutes, %d) MINUTE))'
            . ' ORDER BY id ASC LIMIT %d',
            max(0, $afterId), SourceType::ICS, SourceType::PDF_URL, SourceType::RSS, SourceStatus::ACTIVE, SourceStatus::UNRELIABLE,
            $now, Source::DEFAULT_POLL_INTERVAL_MINUTES, max(1, min(50, $limit))
        ));

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** @return array<string, mixed> the feed's conditional-GET validators and last content hash */
    public function checkpoint(int $sourceId): array
    {
        $row = $this->fetchRow($this->database->prepare('SELECT checkpoint FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1', $sourceId));
        $value = json_decode((string) ($row['checkpoint'] ?? ''), true);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $checkpoint */
    public function saveCheckpoint(int $sourceId, array $checkpoint): void
    {
        $this->update($sourceId, [
            'checkpoint' => json_encode($checkpoint, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'updated_at' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }

    public function save(Source $source): Source
    {
        return $this->transaction(fn (string $now): Source => $this->write($source, $now));
    }

    /** Makes $email the parish's official source unless it already has one; returns whether it did. */
    public function registerOfficialEmailIfMissing(int $parishId, string $email): bool
    {
        self::assertParish($parishId);
        $email = SourceType::normalizeIdentifier(SourceType::EMAIL, $email);

        return $this->transaction(function (string $now) use ($parishId, $email): bool {
            $this->lockParish($parishId);
            $table = $this->tableName();
            if ($this->fetchRow($this->database->prepare(
                "SELECT id FROM {$table} WHERE parish_id = %d AND role = %s ORDER BY id ASC LIMIT 1 FOR UPDATE",
                $parishId,
                SourceRole::OFFICIAL
            )) !== null) {
                return false;
            }
            $row = $this->fetchRow($this->database->prepare(
                "SELECT * FROM {$table} WHERE parish_id = %d AND type = %s AND identifier = %s LIMIT 1 FOR UPDATE",
                $parishId,
                SourceType::EMAIL,
                $email
            ));
            $old = $row === null ? null : self::source($row);
            $this->write(new Source(
                $old->id ?? 0, $parishId, SourceType::EMAIL, $email, SourceRole::OFFICIAL, $old->status ?? SourceStatus::ACTIVE,
                $old?->pollIntervalMinutes, $old?->lastCheckedAt, $old?->lastSuccessAt, $old?->lastItemAt,
                $old->consecutiveFailures ?? 0, $old?->lastError, $old->trusted ?? false
            ), $now, true);

            return true;
        });
    }

    private function write(Source $source, string $now, bool $parishLocked = false): Source
    {
        if ($source->parishId !== null && ! $parishLocked) {
            $this->lockParish($source->parishId);
        }
        if ($source->id > 0) {
            $current = $this->fetchRow($this->database->prepare(
                'SELECT id, parish_id FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1 FOR UPDATE',
                $source->id
            ));
            if ($current === null || self::nullableId($current['parish_id'] ?? null) !== $source->parishId) {
                throw new DomainException('The source could not be found in this parish.');
            }
        }
        $this->assertIdentifierAvailable($source);
        $values = [
            'parish_id' => $source->parishId, 'type' => $source->type, 'identifier' => $source->identifier, 'role' => $source->role,
            'status' => $source->status, 'trusted' => $source->trusted ? 1 : 0,
            'poll_interval_minutes' => $source->pollIntervalMinutes, 'updated_at' => $now,
        ];
        if ($source->id > 0) {
            $this->update($source->id, $values);
            $sourceId = $source->id;
        } else {
            $sourceId = $this->insert($values + ['created_at' => $now]);
        }
        if ($source->parishId !== null) {
            $table = $this->tableName();
            $parishes = $this->database->prefix() . 'adct_pi_parishes';
            if ($source->role === SourceRole::OFFICIAL) {
                $this->execute($this->database->prepare(
                    "UPDATE {$table} SET role = %s, updated_at = %s WHERE parish_id = %d AND role = %s AND id <> %d",
                    SourceRole::MONITORED, $now, $source->parishId, SourceRole::OFFICIAL, $sourceId
                ), 'demote the previous official parish source');
                $this->execute($this->database->prepare(
                    "UPDATE {$parishes} SET official_source_id = %d, updated_at = %s WHERE id = %d",
                    $sourceId, $now, $source->parishId
                ), 'set the parish official source');
            } else {
                $this->execute($this->database->prepare(
                    "UPDATE {$parishes} SET official_source_id = NULL, updated_at = %s WHERE id = %d AND official_source_id = %d",
                    $now, $source->parishId, $sourceId
                ), 'clear the parish official source');
            }
        }

        return $this->findSource($sourceId) ?? throw new RuntimeException('The saved source could not be read back.');
    }

    private function assertIdentifierAvailable(Source $source): void
    {
        $arguments = $source->parishId === null ? [] : [$source->parishId];
        array_push($arguments, $source->type, $source->identifier, $source->id);
        $duplicate = $this->fetchRow($this->database->prepare(
            'SELECT id FROM ' . $this->tableName() . ' WHERE ' . ($source->parishId === null ? 'parish_id IS NULL' : 'parish_id = %d')
            . ' AND type = %s AND identifier = %s AND id <> %d LIMIT 1 FOR UPDATE',
            ...$arguments
        ));
        if ($duplicate !== null) {
            throw new DomainException('This source identifier is already registered in the same scope.');
        }
    }

    private function lockParish(int $parishId): void
    {
        $row = $this->fetchRow($this->database->prepare(
            'SELECT id FROM ' . $this->database->prefix() . 'adct_pi_parishes WHERE id = %d LIMIT 1 FOR UPDATE',
            $parishId
        ));
        if ((int) ($row['id'] ?? 0) !== $parishId) {
            throw new DomainException('The parish for this source could not be found.');
        }
    }

    /**
     * @template T
     * @param Closure(string): T $work given the UTC timestamp of the write
     * @return T
     */
    private function transaction(Closure $work): mixed
    {
        $this->execute('START TRANSACTION', 'start a source update');
        try {
            $result = $work($this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            $this->execute('COMMIT', 'commit a source update');

            return $result;
        } catch (Throwable $failure) {
            $this->database->clearLastError();
            $this->database->query('ROLLBACK');
            throw $failure;
        }
    }

    private function execute(string $query, string $operation): void
    {
        $this->database->clearLastError();
        if ($this->database->query($query) === false) {
            throw new RuntimeException('Could not ' . $operation . ': ' . $this->database->lastError());
        }
    }

    private function adminFrom(): string
    {
        return $this->tableName() . ' s LEFT JOIN ' . $this->database->prefix() . 'adct_pi_parishes p ON p.id = s.parish_id';
    }

    /**
     * @param array<string, mixed> $filters search, parish_id (0 = archdiocese-wide), type, role, status
     * @return array{0: string, 1: list<scalar>}
     */
    private function adminWhere(array $filters): array
    {
        $conditions = [];
        $arguments = [];
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $pattern = '%' . $this->database->escapeLike($search) . '%';
            $conditions[] = '(s.identifier LIKE %s OR p.name LIKE %s)';
            array_push($arguments, $pattern, $pattern);
        }
        $parishId = $filters['parish_id'] ?? null;
        if ($parishId !== null && $parishId !== '') {
            if (! is_numeric($parishId) || (int) $parishId < 0) {
                throw new InvalidArgumentException('The parish source filter is not valid.');
            }
            if ((int) $parishId === 0) {
                $conditions[] = 's.parish_id IS NULL';
            } else {
                $conditions[] = 's.parish_id = %d';
                $arguments[] = (int) $parishId;
            }
        }
        foreach (['type' => SourceType::class, 'role' => SourceRole::class, 'status' => SourceStatus::class] as $column => $values) {
            $value = trim((string) ($filters[$column] ?? ''));
            if ($value !== '') {
                $values::assertValid($value);
                $conditions[] = "s.{$column} = %s";
                $arguments[] = $value;
            }
        }

        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $arguments];
    }

    private static function assertParish(int $parishId): void
    {
        if ($parishId < 1) {
            throw new InvalidArgumentException('A parish ID must be positive.');
        }
    }

    /** @param array<string, mixed> $row */
    private static function source(array $row): Source
    {
        if ((int) ($row['id'] ?? 0) < 1) {
            throw new RuntimeException('A stored source has an invalid ID.');
        }
        $text = static fn (mixed $value): ?string => $value === null || (string) $value === '' ? null : (string) $value;
        try {
            return new Source(
                (int) $row['id'],
                self::nullableId($row['parish_id'] ?? null),
                (string) ($row['type'] ?? ''),
                (string) ($row['identifier'] ?? ''),
                (string) ($row['role'] ?? ''),
                (string) ($row['status'] ?? ''),
                self::nullableId($row['poll_interval_minutes'] ?? null),
                $text($row['last_checked_at'] ?? null),
                $text($row['last_success_at'] ?? null),
                $text($row['last_item_at'] ?? null),
                (int) ($row['consecutive_failures'] ?? 0),
                $text($row['last_error'] ?? null),
                (int) ($row['trusted'] ?? 0) === 1
            );
        } catch (InvalidArgumentException $failure) {
            throw new RuntimeException('A stored source has invalid registry data.', 0, $failure);
        }
    }

    private static function nullableId(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
