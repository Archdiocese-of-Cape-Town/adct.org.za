<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Review;

/**
 * Per-field AI provenance (ADR 0032), read from the `ai_fields_filled` list the parser stores in a candidate's
 * fields. The AI only fills fields the rule-based parser left empty, so this list is everything it supplied.
 * A field a person later changed is dropped from the list (see without()).
 */
final class AiFilledFields
{
    /** Fields that decide what and when: an AI value here always needs a person's approval. */
    public const KEY_FIELDS = ['title', 'event_date', 'event_time', 'venue'];

    public const LABELS = [
        'title' => 'Title',
        'event_date' => 'Date',
        'event_time' => 'Time',
        'venue' => 'Venue',
        'description' => 'Description',
        'event_type' => 'Event type',
    ];

    /**
     * The AI-filled fields that still hold a value, in LABELS order.
     *
     * @param array<string, mixed> $fields
     * @return list<string>
     */
    public static function of(array $fields): array
    {
        $listed = $fields['ai_fields_filled'] ?? [];
        if (! is_array($listed)) {
            return [];
        }

        return array_values(array_filter(
            array_keys(self::LABELS),
            static fn (string $key): bool => in_array($key, $listed, true)
                && ! in_array($fields[$key] ?? null, [null, ''], true)
        ));
    }

    /**
     * @param array<string, mixed> $fields
     * @return list<string>
     */
    public static function keyFields(array $fields): array
    {
        return array_values(array_intersect(self::of($fields), self::KEY_FIELDS));
    }

    /**
     * The fields with $changed removed from the AI list: a person typed those values. A changed
     * `venue_id` replaces the AI's venue text too.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $changed
     * @return array<string, mixed>
     */
    public static function without(array $fields, array $changed): array
    {
        $listed = $fields['ai_fields_filled'] ?? null;
        if (! is_array($listed) || $listed === []) {
            return $fields;
        }
        if (in_array('venue_id', $changed, true)) {
            $changed[] = 'venue';
        }
        $kept = array_values(array_diff($listed, $changed));
        if ($kept === []) {
            unset($fields['ai_fields_filled']);
        } else {
            $fields['ai_fields_filled'] = $kept;
        }

        return $fields;
    }

    /** @param list<string> $keys */
    public static function labels(array $keys): string
    {
        return implode(', ', array_map(static fn (string $key): string => self::LABELS[$key] ?? $key, $keys));
    }

    /**
     * The warning an approver reads, or null when the AI filled nothing that is still there.
     *
     * @param array<string, mixed> $fields
     */
    public static function sentence(array $fields): ?string
    {
        return self::sentenceFor(self::of($fields));
    }

    /** @param list<string> $keys from of() */
    public static function sentenceFor(array $keys): ?string
    {
        return $keys === [] ? null
            : 'Filled in by AI, not read by the parser: ' . self::labels($keys)
                . '. Check ' . (count($keys) === 1 ? 'it' : 'them') . ' against the original message before approving.';
    }
}
