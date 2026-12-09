<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Public;

use ADCT\ParishIntake\Core\Events\KnownPlace;
use ADCT\ParishIntake\Core\Ports\PlaceCoordinateLookupInterface;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

/** The parish and venue names that carry a pin, for the public listing's suburb lookup (no paid geocoding). */
final class PlaceCoordinateLookup implements PlaceCoordinateLookupInterface
{
    /** Roughly 120 parishes are seeded; the cap leaves room for venues without reading a huge table. */
    public const HARD_LIMIT = 5000;

    public function __construct(private readonly DatabaseConnectionInterface $database)
    {
    }

    /** @return list<KnownPlace> */
    public function placesWithCoordinates(int $limit): array
    {
        $parishes = $this->database->prefix() . 'adct_pi_parishes';
        $venues = $this->database->prefix() . 'adct_pi_venues';
        // Every name a visitor might type: parish name, area and suburb, venue name and suburb.
        $branches = [];
        foreach ([[$parishes, 'name'], [$parishes, 'area'], [$parishes, 'suburb'], [$venues, 'name'], [$venues, 'suburb']] as [$table, $column]) {
            $branches[] = "SELECT id, {$column}, latitude, longitude FROM {$table}"
                . " WHERE status = 'active' AND latitude IS NOT NULL AND longitude IS NOT NULL"
                . " AND {$column} <> '' AND {$column} IS NOT NULL";
        }
        // Only the integer cap goes through prepare(); visitor input never reaches this SQL.
        $rows = $this->results($this->database->prepare(
            'SELECT name, latitude, longitude FROM (' . implode(' UNION ALL ', $branches) . ') AS places'
            . ' ORDER BY name ASC, latitude ASC, longitude ASC LIMIT %d',
            max(1, min($limit, self::HARD_LIMIT))
        ), 'The suburb lookup failed: ');

        $places = [];
        foreach ($rows as $row) {
            if (is_string($row['name'] ?? null) && is_numeric($row['latitude'] ?? null) && is_numeric($row['longitude'] ?? null)) {
                try {
                    $places[] = new KnownPlace($row['name'], (float) $row['latitude'], (float) $row['longitude']);
                } catch (InvalidArgumentException) {
                    // Off the map: skip the row.
                }
            }
        }
        return $places;
    }

    /** @return list<string> */
    public function suburbNames(int $limit): array
    {
        $parishes = $this->database->prefix() . 'adct_pi_parishes';
        $venues = $this->database->prefix() . 'adct_pi_venues';
        $rows = $this->results($this->database->prepare(
            "SELECT DISTINCT name FROM (SELECT suburb AS name FROM {$parishes} WHERE suburb IS NOT NULL AND suburb <> ''"
            . " UNION SELECT area AS name FROM {$parishes} WHERE area IS NOT NULL AND area <> ''"
            . " UNION SELECT suburb AS name FROM {$venues} WHERE suburb IS NOT NULL AND suburb <> '') AS names"
            . ' ORDER BY name ASC LIMIT %d',
            max(1, min($limit, self::HARD_LIMIT))
        ), 'The suburb list failed: ');

        $names = [];
        foreach ($rows as $row) {
            if (is_string($row['name'] ?? null) && trim($row['name']) !== '') {
                $names[] = trim($row['name']);
            }
        }
        return $names;
    }

    /** @return list<array<string, mixed>> */
    private function results(string $query, string $failure): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException($failure . $this->database->lastError());
        }
        return $rows;
    }
}
