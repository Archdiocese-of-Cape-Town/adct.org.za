<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Sources;

/**
 * One item of a calendar feed, already mapped to candidate fields (ADR 0031). Its text came from the
 * feed, so it is untrusted: plain text only, and it only ever becomes a candidate for review.
 */
final class FeedEvent
{
    /**
     * @param array<string, mixed> $fields candidate fields (title, event_date, ...)
     * @param array<string, mixed> $recurrence ['rrule' => ...] or []
     * @param list<string> $notes shown to the reviewer
     * @param string|null $lastEndUtc when its last occurrence is over ('Y-m-d H:i:s' UTC; for an all-day event the end of its last day in the site's time zone), or null for a series with no end in sight
     */
    public function __construct(
        public readonly string $key,
        public readonly string $uid,
        public readonly int $sequence,
        public readonly bool $cancelled,
        public readonly array $fields,
        public readonly array $recurrence,
        public readonly ?string $lastEndUtc,
        public readonly array $notes = []
    ) {
    }

    /** The item's identity: UID plus RECURRENCE-ID, so a moved instance is its own item. */
    public static function keyOf(string $uid, string $recurrenceId): string
    {
        return hash('sha256', $uid . '|' . $recurrenceId);
    }

    /**
     * What we would show. DTSTAMP is not part of it (feeds such as Google's rewrite it on every export), and
     * neither is SEQUENCE: a higher sequence with the same content changes nothing a visitor sees.
     */
    public function contentHash(): string
    {
        return hash('sha256', json_encode([$this->fields, $this->recurrence, $this->cancelled], JSON_THROW_ON_ERROR));
    }

    /** Feed text as one plain, capped line or block: tags and control characters removed, entities decoded. */
    public static function plainText(string $value, int $maxCharacters, bool $multiline = false): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        $value = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $value) ?? $value;
        $value = preg_replace('~<\s*(br|/p|/div|/li)\b[^>]*>~i', "\n", $value) ?? $value;
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $value) ?? '';
        $value = $multiline
            ? trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n{3,}/u", "\n\n", $value) ?? $value) ?? $value)
            : trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return mb_substr($value, 0, $maxCharacters);
    }
}
