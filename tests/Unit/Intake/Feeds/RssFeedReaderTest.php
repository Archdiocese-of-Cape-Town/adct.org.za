<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\FoundItems;
use ADCT\ParishIntake\Intake\Feeds\RssFeedReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0033: RSS and Atom read by SimplePie (WordPress's copy; the dev package here), as plain untrusted text. */
final class RssFeedReaderTest extends TestCase
{
    private const FEED = 'https://fictional-parish.example.test/feed/';

    public function testAnRssFeedGivesEachItemAsPlainTextWithItsKeyLinkAndDate(): void
    {
        $items = (new RssFeedReader())->read(self::fixture('parish-news.rss'), self::FEED);

        self::assertCount(4, $items);
        self::assertSame([
            'key' => FoundItems::key('fictional-parish-post-41', '', ''),
            'title' => 'Feast Day Mass',
            'link' => 'https://www.fictional-parish.example.test/news/feast-day-mass',
            'text' => 'Join us for our Feast Day Mass on Sunday 7 March 2027 at 10:00 at St Fictional Church, Fictional Road.',
            'published' => strtotime('2026-12-11 07:00:00 UTC'),
        ], $items[0]);
        self::assertStringNotContainsString('alert', $items[0]['text'], 'scripts are dropped, not shown');
        self::assertNotSame($items[1]['key'], $items[2]['key']);
    }

    public function testAnAtomFeedDecodesEntitiesOnceAndKeepsNoMarkup(): void
    {
        $items = (new RssFeedReader())->read(self::fixture('parish-news.atom'), self::FEED);

        self::assertSame('Advent & Christmas services', $items[0]['title']);
        self::assertSame('Christmas Eve Mass on Thursday 24 December 2026 at 20:00.', $items[0]['text']);
        self::assertSame('https://fictional-parish.example.test/2026/12/advent', $items[0]['link']);
    }

    public function testALinkThatIsNotHttpIsDropped(): void
    {
        $body = '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title><item><title>Talk</title>'
            . '<link>javascript:alert(1)</link><description>On 1 March 2027.</description></item></channel></rss>';

        self::assertSame('', (new RssFeedReader())->read($body, self::FEED)[0]['link']);
    }

    public function testARelativeLinkResolvesAgainstTheFeedAddress(): void
    {
        $body = '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title><item><title>Talk</title>'
            . '<link>/2027/03/talk</link><description>On 1 March 2027.</description></item></channel></rss>';

        self::assertSame('https://fictional-parish.example.test/2027/03/talk', (new RssFeedReader())->read($body, self::FEED)[0]['link']);
    }

    public function testAPageThatIsNotAFeedIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The address did not return an RSS or Atom feed.');

        (new RssFeedReader())->read('<!doctype html><html><body><p>Welcome to our parish</p></body></html>', self::FEED);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/' . $name);
    }
}
