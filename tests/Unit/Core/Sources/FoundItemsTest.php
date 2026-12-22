<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Sources;

use ADCT\ParishIntake\Core\Sources\FoundItems;
use PHPUnit\Framework\TestCase;

/** ADR 0033: which web feed items one poll reads, and which parsed events are worth asking about. */
final class FoundItemsTest extends TestCase
{
    private const NOW = 1_797_000_000;

    public function testUnseenItemsAreTakenOldestFirstUpToTheLimitAndTheRestWait(): void
    {
        $items = [self::item('d', self::NOW - 100), self::item('c', self::NOW - 200), self::item('b', self::NOW - 300), self::item('a', self::NOW - 400)];

        $batch = FoundItems::batch($items, ['b' => []], self::NOW, 2);

        self::assertSame(['a', 'c'], array_column($batch['take'], 'key'));
        self::assertSame([], $batch['skip']);
        self::assertTrue($batch['more']);
        self::assertFalse(FoundItems::batch($items, ['b' => []], self::NOW, 3)['more']);
    }

    public function testOldItemsAreOnlyRememberedAndUndatedOnesCountAsNewInReverseFeedOrder(): void
    {
        $old = self::NOW - (FoundItems::MAX_AGE_DAYS + 1) * 86400;
        $items = [self::item('newest', null), self::item('older', null), self::item('archive', $old), self::item('newest', null)];

        $batch = FoundItems::batch($items, [], self::NOW, 10);

        self::assertSame(['older', 'newest'], array_column($batch['take'], 'key'), 'a repeated item is read once');
        self::assertSame(['archive'], array_column($batch['skip'], 'key'));
        self::assertFalse($batch['more']);
    }

    public function testTheItemKeyPrefersTheFeedsIdThenTheLinkThenTheTitle(): void
    {
        self::assertSame(FoundItems::key('guid-1', 'https://a.test/x', 'T'), FoundItems::key(' guid-1 ', 'https://a.test/y', 'U'));
        self::assertSame(FoundItems::key('', 'https://a.test/x', 'T'), FoundItems::key('', 'https://a.test/x', 'U'));
        self::assertNotSame(FoundItems::key('', '', 'T'), FoundItems::key('', '', 'U'));
        self::assertSame(64, strlen(FoundItems::key('', '', '')));
    }

    public function testOnlyAParsedDateStillAheadIsAnEvent(): void
    {
        self::assertTrue(FoundItems::isUpcomingEvent(['event_date' => '2026-12-13'], '2026-12-13'));
        self::assertTrue(FoundItems::isUpcomingEvent(['event_date' => '2026-12-01', 'event_end_date' => '2026-12-20'], '2026-12-13'));
        self::assertFalse(FoundItems::isUpcomingEvent(['event_date' => '2026-12-12'], '2026-12-13'));
        self::assertFalse(FoundItems::isUpcomingEvent(['title' => 'Thank you for the hampers'], '2026-12-13'));
        self::assertFalse(FoundItems::isUpcomingEvent(['event_date' => 'next Sunday'], '2026-12-13'));
    }

    public function testTheSiteLabelIsTheHostWithoutWww(): void
    {
        self::assertSame('fictional-parish.example.test', FoundItems::siteLabel('https://www.Fictional-Parish.example.test/feed/'));
        self::assertSame('news.example.test', FoundItems::siteLabel('https://news.example.test/feed'));
        self::assertSame('the web', FoundItems::siteLabel('not a url'));
    }

    /** @return array{key: string, published: int|null} */
    private static function item(string $key, ?int $published): array
    {
        return ['key' => $key, 'published' => $published];
    }
}
