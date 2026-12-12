<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\Venue;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Parish venues. Every write locks the parish row and leaves exactly one active default per parish that has an
 * active venue, so concurrent edits cannot leave a parish with zero or two defaults.
 */
class VenueRepository extends DirectoryRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_venues';

    protected const FIELD_FORMATS = [
        'parish_id' => '%d', 'source_parish_id' => '%d', 'name' => '%s', 'aliases' => '%s', 'address' => '%s',
        'suburb' => '%s', 'latitude' => '%f', 'longitude' => '%f', 'is_default' => '%d', 'status' => '%s',
        'created_at' => '%s', 'updated_at' => '%s',
    ];

    /** @return list<Venue> active venues of active parishes */
    public function findActiveVenues(): array
    {
        return $this->venues('SELECT v.* FROM ' . $this->tableName() . ' v INNER JOIN ' . $this->database->prefix()
            . "adct_pi_parishes p ON p.id = v.parish_id WHERE v.status = 'active' AND p.status = 'active' "
            . 'ORDER BY v.parish_id ASC, v.id ASC');
    }

    /** @return list<Venue> */
    public function findForParish(int $parishId): array
    {
        self::assertId($parishId, 'A parish ID must be positive.');

        return $this->venues($this->database->prepare('SELECT * FROM ' . $this->tableName() . ' WHERE parish_id = %d ORDER BY id ASC', $parishId));
    }

    /** @return list<Venue> */
    public function findForEventEditor(): array
    {
        return $this->venues('SELECT * FROM ' . $this->tableName() . ' ORDER BY parish_id ASC, name ASC, id ASC');
    }

    public function findVenue(int $venueId): ?Venue
    {
        self::assertId($venueId, 'A venue ID must be positive.');
        $row = $this->fetchRow($this->database->prepare('SELECT * FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1', $venueId));

        return $row === null ? null : self::venue($row);
    }

    public function saveVenue(Venue $venue, string $timestamp): Venue
    {
        self::assertVenue($venue);

        return $this->transaction(function () use ($venue, $timestamp): Venue {
            $this->lockParish($venue->parishId);
            $values = $this->values($venue, $timestamp);
            if ($venue->id > 0) {
                $current = $this->findVenue($venue->id);
                if ($current === null || $current->parishId !== $venue->parishId) {
                    throw new DomainException('The parish venue could not be found.');
                }
                if ($current->isDefault && ! $venue->isDefault && $venue->status === Venue::ACTIVE) {
                    throw new DomainException('Set another active venue as the parish default before unsetting this one.');
                }
                $this->update($venue->id, $values);
                $venueId = $venue->id;
            } else {
                $venueId = $this->insert($values + ['created_at' => $timestamp]);
            }
            $venue->status === Venue::ACTIVE && $venue->isDefault
                ? $this->setDefault($venue->parishId, $venueId, $timestamp)
                : $this->repairDefault($venue->parishId, $timestamp);

            return $this->findVenue($venueId) ?? throw new RuntimeException('The saved parish venue could not be read back.');
        }, true);
    }

    public function setDefaultForParish(int $parishId, int $venueId, string $timestamp): void
    {
        self::assertId($parishId, 'A parish ID must be positive.');
        self::assertId($venueId, 'A venue ID must be positive.');
        $this->transaction(function () use ($parishId, $venueId, $timestamp): void {
            $this->lockParish($parishId);
            $target = $this->fetchRow($this->database->prepare(
                'SELECT id, parish_id, status FROM ' . $this->tableName() . ' WHERE id = %d LIMIT 1',
                $venueId
            ));
            if ($target === null || (int) ($target['parish_id'] ?? 0) !== $parishId || ($target['status'] ?? '') !== Venue::ACTIVE) {
                throw new DomainException('Choose an active venue belonging to this parish.');
            }
            $this->setDefault($parishId, $venueId, $timestamp);
        }, true);
    }

    /** Deactivates a venue; a default needs an active replacement, which becomes the default. */
    public function deactivateVenue(int $parishId, int $venueId, ?int $replacementDefaultVenueId, string $timestamp): void
    {
        $this->changeStatus($parishId, $venueId, Venue::INACTIVE, $timestamp, function (Venue $venue) use ($parishId, $replacementDefaultVenueId): ?int {
            if ($replacementDefaultVenueId === null && $venue->isDefault) {
                throw new DomainException('An active replacement venue is required before deactivation.');
            }
            if ($replacementDefaultVenueId !== null) {
                $replacement = $this->findVenue($replacementDefaultVenueId);
                if ($replacement === null || $replacement->parishId !== $parishId || $replacement->status !== Venue::ACTIVE) {
                    throw new DomainException('Choose an active replacement venue belonging to this parish.');
                }
            }

            return $replacementDefaultVenueId;
        });
    }

    public function reactivateVenue(int $parishId, int $venueId, bool $makeDefault, string $timestamp): void
    {
        $this->changeStatus($parishId, $venueId, Venue::ACTIVE, $timestamp, static fn (): ?int => $makeDefault ? $venueId : null);
    }

    /** Gives a parish its first venue, as default, or repairs its default flag; true when anything changed. */
    public function ensureDefaultVenue(Venue $venue, string $timestamp): bool
    {
        self::assertVenue($venue);

        return $this->transaction(function () use ($venue, $timestamp): bool {
            $this->lockParish($venue->parishId);
            if ($this->findForParish($venue->parishId) !== []) {
                return $this->repairDefault($venue->parishId, $timestamp);
            }
            $id = $this->insert($this->values(new Venue(
                $venue->id, $venue->parishId, $venue->name, $venue->aliases, $venue->address, $venue->suburb,
                $venue->latitude, $venue->longitude, true, Venue::ACTIVE, $venue->sourceParishId
            ), $timestamp) + ['created_at' => $timestamp]);
            $this->setDefault($venue->parishId, $id, $timestamp);

            return true;
        });
    }

    /** An outstation's own venue under its mother parish; idempotent per (parish, source parish). */
    public function insertImportedVenue(Venue $venue, string $timestamp): bool
    {
        self::assertVenue($venue);
        if ($venue->sourceParishId === null || $venue->sourceParishId < 1 || $venue->id !== 0) {
            throw new InvalidArgumentException('An imported venue needs a source parish and no venue ID.');
        }
        if ($venue->isDefault) {
            throw new InvalidArgumentException('An imported outstation venue cannot replace the parish default.');
        }
        $values = $this->values($venue, $timestamp) + ['created_at' => $timestamp];
        $placeholders = [];
        foreach ($values as $column => $value) {
            $placeholders[] = $value === null ? 'NULL' : static::FIELD_FORMATS[$column];
        }
        $query = 'INSERT INTO ' . $this->tableName() . ' (`' . implode('`, `', array_keys($values)) . '`) VALUES ('
            . implode(', ', $placeholders) . ') ON DUPLICATE KEY UPDATE id = id';

        return $this->changed($this->write(
            $this->database->prepare($query, ...array_values(array_filter($values, static fn (mixed $value): bool => $value !== null))),
            'save the imported outstation venue'
        )) > 0;
    }

    /** @param \Closure(Venue): ?int $defaultAfter checks the change and names the venue to make default, if any */
    private function changeStatus(int $parishId, int $venueId, string $status, string $timestamp, \Closure $defaultAfter): void
    {
        self::assertId($parishId, 'A parish ID must be positive.');
        self::assertId($venueId, 'A venue ID must be positive.');
        $this->transaction(function () use ($parishId, $venueId, $status, $timestamp, $defaultAfter): void {
            $this->lockParish($parishId);
            $venue = $this->findVenue($venueId);
            if ($venue === null || $venue->parishId !== $parishId) {
                throw new DomainException('The parish venue could not be found.');
            }
            $default = $defaultAfter($venue);
            $this->update($venueId, ['status' => $status, 'is_default' => 0, 'updated_at' => $timestamp]);
            $default !== null ? $this->setDefault($parishId, $default, $timestamp) : $this->repairDefault($parishId, $timestamp);
        }, true);
    }

    private function setDefault(int $parishId, int $venueId, string $timestamp): void
    {
        $table = $this->tableName();
        $this->changed($this->write($this->database->prepare(
            "UPDATE {$table} SET is_default = 0, updated_at = %s WHERE parish_id = %d AND is_default <> 0",
            $timestamp,
            $parishId
        ), 'clear the previous parish default'));
        $this->changed($this->write($this->database->prepare(
            "UPDATE {$table} SET is_default = 1, updated_at = %s WHERE id = %d AND parish_id = %d AND status = 'active'",
            $timestamp,
            $venueId,
            $parishId
        ), 'set the parish default'));
    }

    /** Leaves exactly one default among the parish's active venues, preferring the first current default. */
    private function repairDefault(int $parishId, string $timestamp): bool
    {
        $active = array_values(array_filter($this->findForParish($parishId), static fn (Venue $venue): bool => $venue->status === Venue::ACTIVE));
        $defaults = array_values(array_filter($active, static fn (Venue $venue): bool => $venue->isDefault));
        if ($active === [] || count($defaults) === 1) {
            return false;
        }
        $this->setDefault($parishId, ($defaults[0] ?? $active[0])->id, $timestamp);

        return true;
    }

    private function lockParish(int $parishId): void
    {
        $parish = $this->fetchRow($this->database->prepare(
            'SELECT id FROM ' . $this->database->prefix() . 'adct_pi_parishes WHERE id = %d FOR UPDATE',
            $parishId
        ));
        if ($parish === null) {
            throw new DomainException('The parish for this venue could not be found.');
        }
    }

    /** @return array<string, scalar|null> */
    private function values(Venue $venue, string $timestamp): array
    {
        return [
            'parish_id' => $venue->parishId,
            'source_parish_id' => $venue->sourceParishId,
            'name' => $venue->name,
            'aliases' => json_encode($venue->aliases, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'address' => $venue->address,
            'suburb' => $venue->suburb,
            'latitude' => $venue->latitude,
            'longitude' => $venue->longitude,
            'is_default' => $venue->isDefault ? 1 : 0,
            'status' => $venue->status,
            'updated_at' => $timestamp,
        ];
    }

    /** @return list<Venue> */
    private function venues(string $query): array
    {
        return array_map(self::venue(...), $this->fetchRows($query));
    }

    /** @param array<string, mixed> $row */
    private static function venue(array $row): Venue
    {
        $aliases = ($row['aliases'] ?? '') === ''
            ? []
            : json_decode((string) $row['aliases'], true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($aliases)) {
            throw new RuntimeException('Stored venue aliases are not a JSON list.');
        }
        foreach ($aliases as $index => $alias) {
            if (! is_string($alias) || trim($alias) === '') {
                throw new RuntimeException('Stored venue aliases must be non-empty text values.');
            }
            $aliases[$index] = trim($alias);
        }
        $status = (string) ($row['status'] ?? Venue::ACTIVE);
        if (! in_array($status, [Venue::ACTIVE, Venue::INACTIVE], true)) {
            throw new RuntimeException('A stored venue has an invalid status.');
        }
        if ((int) ($row['id'] ?? 0) < 1 || (int) ($row['parish_id'] ?? 0) < 1) {
            throw new RuntimeException('A stored venue has an invalid ID or parish ID.');
        }
        $text = static fn (mixed $value): ?string => $value === null || (string) $value === '' ? null : (string) $value;
        $number = static function (mixed $value): ?float {
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                throw new RuntimeException('A stored venue coordinate is not numeric.');
            }

            return (float) $value;
        };

        return new Venue(
            (int) $row['id'],
            (int) $row['parish_id'],
            (string) ($row['name'] ?? ''),
            array_values($aliases),
            $text($row['address'] ?? null),
            $text($row['suburb'] ?? null),
            $number($row['latitude'] ?? null),
            $number($row['longitude'] ?? null),
            (int) ($row['is_default'] ?? 0) === 1,
            $status,
            isset($row['source_parish_id']) && $row['source_parish_id'] !== '' ? (int) $row['source_parish_id'] : null
        );
    }

    private static function assertVenue(Venue $venue): void
    {
        if ($venue->parishId < 1 || $venue->id < 0) {
            throw new InvalidArgumentException('A venue needs a positive parish ID and a non-negative venue ID.');
        }
        if (trim($venue->name) === '') {
            throw new InvalidArgumentException('A venue name is required.');
        }
        if (! in_array($venue->status, [Venue::ACTIVE, Venue::INACTIVE], true)) {
            throw new InvalidArgumentException('A venue status must be active or inactive.');
        }
        if ($venue->isDefault && $venue->status !== Venue::ACTIVE) {
            throw new InvalidArgumentException('An inactive venue cannot be the parish default.');
        }
        foreach ([[$venue->latitude, 90], [$venue->longitude, 180]] as [$coordinate, $limit]) {
            if ($coordinate !== null && (! is_finite($coordinate) || abs($coordinate) > $limit)) {
                throw new InvalidArgumentException('Venue coordinates are outside their valid ranges.');
            }
        }
    }

    private static function assertId(int $id, string $message): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException($message);
        }
    }
}
