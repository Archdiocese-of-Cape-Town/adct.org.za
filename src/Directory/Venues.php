<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\Venue;
use ADCT\ParishIntake\Core\Directory\VenueDataValidator;
use ADCT\ParishIntake\Core\Directory\VenueNameNormalizer;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

/** Venue editing rules for the parish screen, and venue seeding from the parish directory. */
final class Venues
{
    public function __construct(private VenueRepository $venues, private ClockInterface $clock)
    {
    }

    /** @param array<string, mixed> $input the venue form; venue 0 adds one */
    public function save(int $parishId, int $venueId, array $input): Venue
    {
        if ($parishId < 1 || $venueId < 0) {
            throw new InvalidArgumentException('A parish and a valid venue ID are required.');
        }
        $validation = (new VenueDataValidator())->validate($input);
        if ($validation->errors !== []) {
            throw new InvalidArgumentException(implode(' ', $validation->errors));
        }
        $current = $venueId > 0 ? $this->venues->findVenue($venueId) : null;
        if ($venueId > 0 && $current?->parishId !== $parishId) {
            throw new DomainException('The parish venue could not be found.');
        }
        $defaults = array_values(array_filter($this->active($parishId), static fn (Venue $venue): bool => $venue->isDefault));
        $status = $current?->status ?? Venue::ACTIVE;
        $isDefault = $validation->values['is_default'];
        if ($status !== Venue::ACTIVE && $isDefault) {
            throw new DomainException('An inactive venue cannot be the parish default.');
        }
        if ($current?->isDefault && ! $isDefault) {
            throw new DomainException('Select another active venue as the parish default venue before unsetting this one.');
        }
        // The parish's first active venue becomes its default.
        $isDefault = $isDefault || ($status === Venue::ACTIVE && $defaults === []);
        if (! $isDefault && count($defaults) > 1) {
            $this->venues->setDefaultForParish($parishId, $defaults[0]->id, $this->now());
        }
        $values = $validation->values;

        return $this->venues->saveVenue(new Venue(
            $venueId, $parishId, $values['name'], $values['aliases'], $values['address'], $values['suburb'],
            $values['latitude'], $values['longitude'], $isDefault, $status, $current?->sourceParishId
        ), $this->now());
    }

    /** The default passes to another active venue (the other default first); the last active venue stays. */
    public function deactivate(int $parishId, int $venueId): void
    {
        if ($this->find($parishId, $venueId)->status === Venue::INACTIVE) {
            return;
        }
        $others = array_values(array_filter($this->active($parishId), static fn (Venue $venue): bool => $venue->id !== $venueId));
        if ($others === []) {
            throw new DomainException('The last active venue cannot be deactivated.');
        }
        $defaults = array_values(array_filter($others, static fn (Venue $venue): bool => $venue->isDefault));
        $this->venues->deactivateVenue($parishId, $venueId, ($defaults[0] ?? $others[0])->id, $this->now());
    }

    /** A reactivated venue becomes the default only when the parish has none. */
    public function reactivate(int $parishId, int $venueId): void
    {
        if ($this->find($parishId, $venueId)->status === Venue::ACTIVE) {
            return;
        }
        $defaults = array_values(array_filter($this->active($parishId), static fn (Venue $venue): bool => $venue->isDefault));
        if (count($defaults) > 1) {
            $this->venues->setDefaultForParish($parishId, $defaults[0]->id, $this->now());
        }
        $this->venues->reactivateVenue($parishId, $venueId, $defaults === [], $this->now());
    }

    /**
     * Gives every parish a default venue (its church, else its name) and every outstation or mass centre a
     * venue under its parent parish. Repeatable: existing venues are kept. Returns how many changed.
     *
     * @param list<array<string, mixed>> $parishes rows from ParishRepository::findAllForImport()
     */
    public function importFromParishes(array $parishes): int
    {
        $timestamp = $this->now();
        $changed = 0;
        foreach ($parishes as $parish) {
            $venue = self::fromParish($parish, (int) ($parish['id'] ?? 0), true, null);
            if ($venue !== null && $this->venues->ensureDefaultVenue($venue, $timestamp)) {
                ++$changed;
            }
        }
        foreach ($parishes as $parish) {
            $id = (int) ($parish['id'] ?? 0);
            $parentId = (int) ($parish['parent_parish_id'] ?? 0);
            if (! in_array(strtolower(trim((string) ($parish['kind'] ?? ''))), ['outstation', 'mass_centre'], true)
                || $id < 1 || $parentId < 1 || $parentId === $id) {
                continue;
            }
            $venue = self::fromParish($parish, $parentId, false, $id);
            if ($venue !== null && $this->venues->insertImportedVenue($venue, $timestamp)) {
                ++$changed;
            }
        }

        return $changed;
    }

    /** @param array<string, mixed> $parish */
    private static function fromParish(array $parish, int $parishId, bool $isDefault, ?int $sourceParishId): ?Venue
    {
        $parishName = trim((string) ($parish['name'] ?? ''));
        $church = trim((string) ($parish['church'] ?? ''));
        $name = $church !== '' ? $church : $parishName;
        if ($parishId < 1 || $name === '') {
            return null;
        }
        $normalizer = new VenueNameNormalizer();
        $aliases = $parishName === '' || $normalizer->normalize($name) === $normalizer->normalize($parishName) ? [] : [$parishName];
        $text = static fn (mixed $value): ?string => trim((string) ($value ?? '')) === '' ? null : trim((string) $value);
        $coordinate = static fn (mixed $value, float $limit): ?float => is_numeric($value) && is_finite((float) $value)
            && abs((float) $value) <= $limit ? (float) $value : null;

        return new Venue(
            0, $parishId, $name, $aliases, $text($parish['address'] ?? null), $text($parish['suburb'] ?? null),
            $coordinate($parish['latitude'] ?? null, 90.0), $coordinate($parish['longitude'] ?? null, 180.0),
            $isDefault, Venue::ACTIVE, $sourceParishId
        );
    }

    /** @return list<Venue> */
    private function active(int $parishId): array
    {
        return array_values(array_filter($this->venues->findForParish($parishId), static fn (Venue $venue): bool => $venue->status === Venue::ACTIVE));
    }

    private function find(int $parishId, int $venueId): Venue
    {
        if ($parishId < 1 || $venueId < 1) {
            throw new InvalidArgumentException('A parish and venue ID are required.');
        }
        $venue = $this->venues->findVenue($venueId);
        if ($venue?->parishId !== $parishId) {
            throw new DomainException('The parish venue could not be found.');
        }

        return $venue;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
