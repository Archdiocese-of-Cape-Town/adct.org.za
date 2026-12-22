<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Sources;

/**
 * ADR 0033: which items of a monitored web feed are read in one poll. Pure rules; the poller applies them.
 * Unseen items are taken oldest first, at most N per poll, so a large first feed is spread over several runs.
 * Items older than MAX_AGE_DAYS are only remembered: a feed's archive is not news.
 */
final class FoundItems
{
    public const MAX_AGE_DAYS = 30;

    /** The item's identity in its feed: the feed's own id (guid), else its link, else its title. */
    public static function key(string $id, string $link, string $title): string
    {
        $identity = trim($id) !== '' ? trim($id) : (trim($link) !== '' ? trim($link) : trim($title));

        return hash('sha256', 'feed-item|' . $identity);
    }

    /**
     * @template T of array{key: string, published: int|null}
     * @param list<T> $items in feed order (feeds list newest first)
     * @param array<string, mixed> $seen stored items keyed by item key
     * @return array{take: list<T>, skip: list<T>, more: bool} take: parse now; skip: too old, remember only;
     *         more: unseen items are left for the next poll
     */
    public static function batch(array $items, array $seen, int $now, int $limit): array
    {
        $cutoff = $now - self::MAX_AGE_DAYS * 86400;
        $fresh = [];
        $skip = [];
        foreach ($items as $index => $item) {
            if (isset($seen[$item['key']])) {
                continue;
            }
            $seen[$item['key']] = true; // a feed may repeat an item
            if ($item['published'] !== null && $item['published'] < $cutoff) {
                $skip[] = $item;
                continue;
            }
            // An undated item counts as new; among equals the feed's own order (newest first) is reversed.
            $fresh[] = [$item['published'] ?? $now, -$index, $item];
        }
        usort($fresh, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $take = array_map(static fn (array $entry): array => $entry[2], array_slice($fresh, 0, max(1, $limit)));

        return ['take' => $take, 'skip' => $skip, 'more' => count($fresh) > count($take)];
    }

    /**
     * A post is only worth asking about when the parser found a date that is still ahead: most posts are
     * news, not events, and a past event cannot be published usefully.
     *
     * @param array<string, mixed> $fields
     */
    public static function isUpcomingEvent(array $fields, string $today): bool
    {
        $date = $fields['event_end_date'] ?? $fields['event_date'] ?? null;

        return is_string($fields['event_date'] ?? null) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $fields['event_date']) === 1
            && is_string($date) && $date >= $today;
    }

    /** "found on <site>": the host without a leading www. */
    public static function siteLabel(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === '' ? 'the web' : (str_starts_with($host, 'www.') ? substr($host, 4) : $host);
    }
}
