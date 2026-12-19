<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use InvalidArgumentException;

class ParishRepository extends DirectoryRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_parishes';

    protected const FIELD_FORMATS = [
        'name' => '%s', 'slug' => '%s', 'area' => '%s', 'church' => '%s', 'kind' => '%s',
        'parent_parish_id' => '%d', 'deanery_id' => '%d', 'address' => '%s', 'suburb' => '%s',
        'latitude' => '%f', 'longitude' => '%f', 'website' => '%s', 'phone' => '%s',
        'official_source_id' => '%d', 'expected_cadence_days' => '%d', 'reminders_enabled' => '%d',
        'status' => '%s', 'notes' => '%s', 'created_at' => '%s', 'updated_at' => '%s',
    ];

    /**
     * @param array<string, mixed> $filters search, kind, deanery_id, status
     * @return array<int, array<string, mixed>>
     */
    public function findForDirectory(array $filters, int $limit, int $offset): array
    {
        [$where, $arguments] = $this->where($filters);
        $arguments[] = max(1, min(100, $limit));
        $arguments[] = max(0, $offset);

        return $this->fetchRows($this->database->prepare(
            $this->withRelations() . $where . ' ORDER BY p.name ASC, p.slug ASC LIMIT %d OFFSET %d',
            ...$arguments
        ));
    }

    /** @param array<string, mixed> $filters */
    public function countForDirectory(array $filters): int
    {
        [$where, $arguments] = $this->where($filters);
        $query = 'SELECT COUNT(*) AS total FROM ' . $this->tableName() . ' p' . $where;

        return (int) ($this->fetchRow($arguments === [] ? $query : $this->database->prepare($query, ...$arguments))['total'] ?? 0);
    }

    /** @return array<string, mixed>|null the parish with its deanery and parent names and slugs */
    public function findWithRelations(int $id): ?array
    {
        return $id < 1 ? null : $this->fetchRow($this->database->prepare($this->withRelations() . ' WHERE p.id = %d LIMIT 1', $id));
    }

    /** @return array<int, array<string, mixed>> every parish with deanery_slug, parent_slug and its first verified office_email */
    public function findAllForImport(): array
    {
        $table = $this->tableName();
        $prefix = $this->database->prefix();

        return $this->fetchRows("SELECT p.*, d.slug AS deanery_slug, parent.slug AS parent_slug, "
            . "(SELECT c.email FROM {$prefix}adct_pi_parish_contacts c "
            . "WHERE c.parish_id = p.id AND c.trust = 'verified' ORDER BY c.id ASC LIMIT 1) AS office_email "
            . "FROM {$table} p LEFT JOIN {$prefix}adct_pi_deaneries d ON d.id = p.deanery_id "
            . "LEFT JOIN {$table} parent ON parent.id = p.parent_parish_id ORDER BY p.name ASC, p.slug ASC");
    }

    /** @return array<int, array{id: int|string, name: string, slug: string, status: string}> */
    public function findForEventEditor(): array
    {
        return $this->fetchRows('SELECT id, name, slug, status FROM ' . $this->tableName() . ' ORDER BY name ASC, slug ASC, id ASC');
    }

    /**
     * ADR 0030: active parishes with what the overdue report needs, and when a contact was last heard from.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findForMonitoring(): array
    {
        $prefix = $this->database->prefix();

        return $this->fetchRows('SELECT p.id, p.name, p.expected_cadence_days, p.reminders_enabled, p.last_received_at, p.created_at,'
            . " d.name AS deanery_name, (SELECT COUNT(*) FROM {$prefix}adct_pi_parish_contacts c WHERE c.parish_id = p.id"
            . " AND c.receives_reminders = 1 AND c.trust IN ('unknown', 'verified')) AS reminder_contacts"
            . ' FROM ' . $this->tableName() . " p LEFT JOIN {$prefix}adct_pi_deaneries d ON d.id = p.deanery_id"
            . " WHERE p.status = 'active' ORDER BY p.name ASC, p.id ASC");
    }

    /** @param list<int> $parishIds */
    public function updateDeaneryForParishes(array $parishIds, ?int $deaneryId, string $updatedAt): int
    {
        if ($parishIds === []) {
            throw new InvalidArgumentException('At least one parish ID is required for a bulk assignment.');
        }
        if ($deaneryId !== null && $deaneryId < 1) {
            throw new InvalidArgumentException('A deanery ID must be positive when set.');
        }
        foreach ($parishIds as $parishId) {
            if (! is_int($parishId) || $parishId < 1) {
                throw new InvalidArgumentException('Parish IDs must be positive integers.');
            }
        }
        $parishIds = array_values(array_unique($parishIds));
        $query = 'UPDATE ' . $this->tableName() . ' SET deanery_id = ' . ($deaneryId === null ? 'NULL' : '%d')
            . ', updated_at = %s WHERE id IN (' . implode(', ', array_fill(0, count($parishIds), '%d')) . ')';
        $arguments = [...($deaneryId === null ? [] : [$deaneryId]), $updatedAt, ...$parishIds];

        return $this->changed($this->write($this->database->prepare($query, ...$arguments), 'save the parish deanery assignments'));
    }

    private function withRelations(): string
    {
        $table = $this->tableName();

        return 'SELECT p.*, d.name AS deanery_name, d.slug AS deanery_slug, parent.name AS parent_name, parent.slug AS parent_slug '
            . "FROM {$table} p LEFT JOIN " . $this->database->prefix() . 'adct_pi_deaneries d ON d.id = p.deanery_id '
            . "LEFT JOIN {$table} parent ON parent.id = p.parent_parish_id";
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<scalar>}
     */
    private function where(array $filters): array
    {
        $conditions = [];
        $arguments = [];
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $conditions[] = '(p.name LIKE %s OR p.slug LIKE %s OR p.area LIKE %s OR p.suburb LIKE %s)';
            array_push($arguments, ...array_fill(0, 4, '%' . $this->database->escapeLike($search) . '%'));
        }
        foreach (['kind' => 'p.kind = %s', 'deanery_id' => 'p.deanery_id = %d', 'status' => 'p.status = %s'] as $key => $condition) {
            $value = $key === 'deanery_id' ? max(0, (int) ($filters[$key] ?? 0)) : trim((string) ($filters[$key] ?? ''));
            if ($value !== '' && $value !== 0) {
                $conditions[] = $condition;
                $arguments[] = $value;
            }
        }

        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $arguments];
    }
}
