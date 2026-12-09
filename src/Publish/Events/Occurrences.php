<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish\Events;

use ADCT\ParishIntake\Core\Events\EventDetails;
use ADCT\ParishIntake\Core\Events\ExpandedOccurrence;
use ADCT\ParishIntake\Core\Events\OccurrenceExpander;
use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\EventTrail;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The adct_pi_occurrences index: expands a published event's schedule into rows and keeps them in step.
 * Not final so tests can stand in for it.
 */
class Occurrences
{
    use EventTrail;

    public function __construct(
        private DatabaseConnectionInterface $database,
        private OccurrenceExpander $expander,
        private ClockInterface $clock,
        private ?Closure $invalidateListing = null
    ) {
    }

    public function nextEventIdAfter(int $eventId): ?int
    {
        if ($eventId < 0) {
            throw new InvalidArgumentException('The event cursor cannot be negative.');
        }
        $row = $this->row($this->database->prepare(
            'SELECT ID FROM ' . $this->table('posts') . ' WHERE post_type = %s AND post_status = %s AND ID > %d ORDER BY ID ASC LIMIT 1',
            EventPostType::POST_TYPE,
            'publish',
            $eventId
        ));
        if ($row === null) {
            return null;
        }
        $next = filter_var($row['ID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($next) || $next <= $eventId) {
            throw new RuntimeException('The occurrence cursor query returned an invalid event ID.');
        }
        return $next;
    }

    /** Re-expand one event; an unpublished, missing or undated event loses its rows instead. */
    public function rebuildEvent(int $eventId, OccurrenceWindow $window, bool $transactional = true): void
    {
        if ($eventId < 1) {
            throw new InvalidArgumentException('An event ID must be positive.');
        }
        $post = get_post($eventId);
        $start = get_post_meta($eventId, 'start_local', true);
        if (! $post instanceof \WP_Post || $post->post_type !== EventPostType::POST_TYPE
            || $post->post_status !== 'publish' || $start === '' || $start === null) {
            $this->deleteEventOccurrences($eventId);
            return;
        }
        if (! is_string($start)) {
            throw new RuntimeException('The event start metadata is not text.');
        }
        $end = $this->textMeta($eventId, 'end_local');
        $rrule = $this->textMeta($eventId, 'rrule');
        $status = $this->textMeta($eventId, 'status_flag');
        $details = new EventDetails(
            $this->idMeta($eventId, 'parish_id'),
            $this->idMeta($eventId, 'venue_id'),
            $start,
            $end === '' ? null : $end,
            $this->booleanMeta($eventId, 'all_day'),
            $rrule === '' ? null : $rrule,
            $this->dateListMeta($eventId, 'exdates'),
            $this->dateListMeta($eventId, 'rdates'),
            false,
            $status === '' ? 'scheduled' : $status,
            null,
            []
        );
        $location = $this->locationForEvent($details->parishId, $details->venueId);
        $this->replaceForEvent(
            $eventId,
            $this->expander->expand($details, $window),
            $details->parishId,
            $this->eventTypeTermId($eventId),
            $location['latitude'],
            $location['longitude'],
            $details->statusFlag === 'cancelled',
            $this->clock->now(),
            $transactional
        );
        if ($transactional && $this->invalidateListing !== null) {
            ($this->invalidateListing)();
        }
    }

    public function deleteEventOccurrences(int $eventId): void
    {
        $this->assertRow($eventId, null, null, null, null);
        $this->transaction(fn () => $this->exec($this->database->prepare(
            'DELETE FROM ' . $this->table('adct_pi_occurrences') . ' WHERE event_id = %d',
            $eventId
        )));
        $this->invalidateListing && ($this->invalidateListing)();
    }

    /** @return list<array{start_utc: string, end_utc: string|null, start_local_date: string, is_cancelled: int|string}> */
    public function upcomingForEvent(int $eventId, DateTimeImmutable $after, int $limit = 5): array
    {
        if ($eventId < 1) {
            throw new InvalidArgumentException('The event ID must be positive.');
        }
        if ($limit < 1 || $limit > 20) {
            throw new InvalidArgumentException('The occurrence limit must be between 1 and 20.');
        }
        return $this->rows($this->database->prepare(
            'SELECT start_utc, end_utc, start_local_date, is_cancelled FROM ' . $this->table('adct_pi_occurrences')
            . ' WHERE event_id = %d AND start_utc >= %s ORDER BY start_utc ASC LIMIT %d',
            $eventId,
            self::utc($after),
            $limit
        ));
    }

    /** @return array{latitude: float|null, longitude: float|null} the venue's pin, else its parish's */
    public function locationForEvent(?int $parishId, ?int $venueId): array
    {
        if (($parishId !== null && $parishId < 1) || ($venueId !== null && $venueId < 1)) {
            throw new InvalidArgumentException('Event parish and venue IDs must be positive when set.');
        }
        $parishes = $this->table('adct_pi_parishes');
        if ($venueId !== null) {
            $row = $this->row($this->database->prepare(
                'SELECT v.parish_id AS venue_parish_id, v.latitude AS venue_latitude, v.longitude AS venue_longitude, '
                . 'p.latitude AS parish_latitude, p.longitude AS parish_longitude FROM ' . $this->table('adct_pi_venues')
                . " v LEFT JOIN {$parishes} p ON p.id = v.parish_id WHERE v.id = %d LIMIT 1",
                $venueId
            ));
            if ($row === null) {
                throw new RuntimeException('The event venue no longer exists.');
            }
            if ($parishId !== null && (int) ($row['venue_parish_id'] ?? 0) !== $parishId) {
                throw new RuntimeException('The event venue no longer belongs to its selected parish.');
            }
            $venue = self::coordinates($row['venue_latitude'] ?? null, $row['venue_longitude'] ?? null);
            return $venue['latitude'] !== null
                ? $venue
                : self::coordinates($row['parish_latitude'] ?? null, $row['parish_longitude'] ?? null);
        }
        if ($parishId === null) {
            return ['latitude' => null, 'longitude' => null];
        }
        $row = $this->row($this->database->prepare("SELECT latitude, longitude FROM {$parishes} WHERE id = %d LIMIT 1", $parishId));
        if ($row === null) {
            throw new RuntimeException('The event parish no longer exists.');
        }
        return self::coordinates($row['latitude'] ?? null, $row['longitude'] ?? null);
    }

    /** @param list<ExpandedOccurrence> $occurrences */
    public function replaceForEvent(
        int $eventId,
        array $occurrences,
        ?int $parishId,
        ?int $eventTypeTermId,
        ?float $latitude,
        ?float $longitude,
        bool $isCancelled,
        DateTimeImmutable $now,
        bool $transactional = true
    ): void {
        $this->assertRow($eventId, $parishId, $eventTypeTermId, $latitude, $longitude);
        if (! array_is_list($occurrences)) {
            throw new InvalidArgumentException('Occurrences must be provided as an ordered list.');
        }
        foreach ($occurrences as $occurrence) {
            if (! $occurrence instanceof ExpandedOccurrence) {
                throw new InvalidArgumentException('Every stored occurrence must be an expanded occurrence.');
            }
        }
        $table = $this->table('adct_pi_occurrences');
        $createdAt = self::utc($now);
        $replace = function () use ($table, $eventId, $occurrences, $parishId, $eventTypeTermId, $latitude, $longitude, $isCancelled, $createdAt): void {
            $this->exec($this->database->prepare("DELETE FROM {$table} WHERE event_id = %d", $eventId));
            foreach ($occurrences as $occurrence) {
                // NULL is written literally so a missing value is never coerced to 0 by prepare().
                $values = [
                    ['%d', $eventId],
                    ['%s', self::utc($occurrence->startLocal)],
                    ['%s', $occurrence->endLocal === null ? null : self::utc($occurrence->endLocal)],
                    ['%s', $occurrence->startLocal->format('Y-m-d')],
                    ['%d', $parishId],
                    ['%d', $eventTypeTermId],
                    ['%f', $latitude],
                    ['%f', $longitude],
                    ['%d', $isCancelled ? 1 : 0],
                    ['%s', $createdAt],
                    ['%s', $createdAt],
                ];
                $this->exec($this->database->prepare(
                    "INSERT INTO {$table} (event_id, start_utc, end_utc, start_local_date, parish_id, event_type_term_id, "
                    . 'latitude, longitude, is_cancelled, created_at, updated_at) VALUES ('
                    . implode(', ', array_map(static fn (array $v): string => $v[1] === null ? 'NULL' : $v[0], $values)) . ')',
                    ...array_values(array_filter(array_column($values, 1), static fn ($v): bool => $v !== null))
                ));
            }
        };
        $transactional ? $this->transaction($replace) : $replace();
    }

    private function transaction(callable $operation): void
    {
        $this->exec('START TRANSACTION');
        try {
            $operation();
            $this->exec('COMMIT');
        } catch (Throwable $failure) {
            try {
                $this->exec('ROLLBACK');
            } catch (Throwable $rollback) {
                throw new RuntimeException(
                    'Occurrence data failed and its transaction could not be rolled back: ' . $rollback->getMessage(),
                    0,
                    $failure
                );
            }
            throw $failure;
        }
    }

    private static function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array{latitude: float|null, longitude: float|null} */
    private static function coordinates(mixed $latitude, mixed $longitude): array
    {
        if ($latitude === null || $longitude === null || $latitude === '' || $longitude === '') {
            return ['latitude' => null, 'longitude' => null];
        }
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            throw new RuntimeException('The event location contains invalid coordinates.');
        }
        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        if (! is_finite($latitude) || ! is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            throw new RuntimeException('The event location contains out-of-range coordinates.');
        }
        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    private function assertRow(int $eventId, ?int $parishId, ?int $termId, ?float $latitude, ?float $longitude): void
    {
        if ($eventId < 1 || ($parishId !== null && $parishId < 1)) {
            throw new InvalidArgumentException('Event and parish IDs are invalid for occurrence storage.');
        }
        if ($termId !== null && $termId < 1) {
            throw new InvalidArgumentException('An event type term ID must be positive when set.');
        }
        if (($latitude === null) !== ($longitude === null)) {
            throw new InvalidArgumentException('Occurrence coordinates must contain both latitude and longitude.');
        }
        self::coordinates($latitude, $longitude);
    }

    private function idMeta(int $postId, string $key): ?int
    {
        $value = get_post_meta($postId, $key, true);
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (! is_int($value) || $value < 0) {
            throw new RuntimeException('The event ' . $key . ' metadata is invalid.');
        }
        return $value === 0 ? null : $value;
    }

    private function textMeta(int $postId, string $key): string
    {
        $value = get_post_meta($postId, $key, true);
        if ($value === null || $value === '') {
            return '';
        }
        if (! is_string($value)) {
            throw new RuntimeException('The event ' . $key . ' metadata is not text.');
        }
        return trim($value);
    }

    private function booleanMeta(int $postId, string $key): bool
    {
        $value = get_post_meta($postId, $key, true);
        if (in_array($value, [true, 1, '1'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0', '', null], true)) {
            return false;
        }
        throw new RuntimeException('The event ' . $key . ' metadata is not a valid boolean.');
    }

    /** @return list<string> */
    private function dateListMeta(int $postId, string $key): array
    {
        $value = get_post_meta($postId, $key, true);
        if ($value === null || $value === '') {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw new RuntimeException('The event ' . $key . ' metadata is not a list.');
        }
        foreach ($value as $date) {
            if (! is_string($date)) {
                throw new RuntimeException('The event ' . $key . ' metadata contains a non-text value.');
            }
        }
        return $value;
    }

    /** The lowest assigned event-type term id, or null. */
    private function eventTypeTermId(int $postId): ?int
    {
        $termIds = wp_get_object_terms($postId, EventPostType::TAXONOMY, ['fields' => 'ids']);
        if (is_wp_error($termIds)) {
            throw new RuntimeException('The event type could not be read: ' . $termIds->get_error_message());
        }
        if (! is_array($termIds)) {
            throw new RuntimeException('The event type query returned an invalid result.');
        }
        $ids = [];
        foreach ($termIds as $termId) {
            $id = filter_var($termId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! is_int($id)) {
                throw new RuntimeException('The event type query returned an invalid term ID.');
            }
            $ids[] = $id;
        }
        return $ids === [] ? null : min($ids);
    }
}
