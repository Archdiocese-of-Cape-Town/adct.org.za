<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Events;

/**
 * What an emailed or fed notice about an event that is already live is allowed to change.
 *
 * A notice rarely restates the whole event ("CANCELLED: Youth Mass this Sunday"), so publishing it as a
 * full replacement would erase the venue, contact, featured flag and description the event already had.
 * This starts from the live event's own candidate-shaped fields (`CandidateFieldSet::fromEvent`) and overlays
 * only what the notice stated:
 *
 * - a cancellation changes nothing but the status, so it overlays nothing at all;
 * - a postponement overlays only the date and time fields it states;
 * - an update overlays each field it states with a non-empty value, but never the parish: a notice is matched
 *   inside the event's own parish and cannot move it.
 *
 * Pure: arrays in, arrays out. Portal changes already start from the live event (ADR 0028) and do not use it.
 */
final class NoticeOverlay
{
    /** The fields that make up when an event happens. */
    private const WHEN = ['event_date', 'event_time', 'event_end_date', 'event_end_time'];

    /** Text or list fields an update overlays when stated non-empty. */
    private const UPDATE_STATED = [
        'title', 'description', 'venue_id', 'status_flag', 'exdates', 'rdates', 'contact', 'event_type',
        ...self::WHEN,
    ];

    /**
     * @param string $kind 'update', 'cancellation' or 'postponement'
     * @param array<string, mixed> $liveFields the live event as candidate fields
     * @param array<string, mixed> $liveRecurrence the live event as candidate recurrence
     * @param array<string, mixed> $fields the notice's candidate fields
     * @param array<string, mixed> $recurrence the notice's candidate recurrence
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the fields and recurrence to publish
     */
    public static function apply(string $kind, array $liveFields, array $liveRecurrence, array $fields, array $recurrence): array
    {
        if ($kind === 'cancellation') {
            return [$liveFields, $liveRecurrence];
        }

        $keys = $kind === 'postponement' ? self::WHEN : self::UPDATE_STATED;
        $merged = $liveFields;
        foreach ($keys as $key) {
            // A free-text contact line (what the parser reads) is not a structured contact record.
            if (self::stated($fields[$key] ?? null) && ($key !== 'contact' || is_array($fields[$key]))) {
                $merged[$key] = $fields[$key];
            }
        }

        // The all-day flag follows a stated time unless the notice states it too.
        if (array_key_exists('all_day', $fields) && is_bool($fields['all_day'])) {
            $merged['all_day'] = $fields['all_day'];
        } elseif (self::stated($fields['event_time'] ?? null)) {
            $merged['all_day'] = false;
        }

        if ($kind === 'update') {
            if (array_key_exists('featured', $fields) && is_bool($fields['featured'])) {
                $merged['featured'] = $fields['featured'];
            }
            if (self::stated($recurrence['rrule'] ?? null)) {
                return [$merged, $recurrence];
            }
        }

        return [$merged, $liveRecurrence];
    }

    private static function stated(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, static fn (mixed $item): bool => self::stated($item)) !== [];
        }

        return $value !== null && $value !== '' && $value !== 0 && $value !== '0' && $value !== false
            && (! is_string($value) || trim($value) !== '');
    }
}
