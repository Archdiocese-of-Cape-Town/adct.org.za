<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Public;

require_once __DIR__ . '/../../Support/WordPressPublicEventStubs.php';
require_once __DIR__ . '/PublicTestDoubles.php';

use ADCT\ParishIntake\Core\Events\IcsCalendar;
use ADCT\ParishIntake\Public\IcsFeed;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/** The feed as a calendar client receives it, re-parsed by an independent RFC 5545 reader (ADR 0019). */
final class IcsFeedTest extends TestCase
{
    private PublicFakeWpdb $wpdb;

    protected function setUp(): void
    {
        $GLOBALS['adct_public_posts'] = [];
        $GLOBALS['adct_publishing_meta'] = [];
        $GLOBALS['adct_public_transients'] = [];
        $GLOBALS['adct_public_terms'] = [PublicTestDoubles::term(7, 'Social', 'social')];
        $this->wpdb = new PublicFakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;

        $this->event(101, 'Parish fête, bring a plate; all welcome', "Hall opens at 17:30.\nBring chairs, café cups & 50% off; ÆØÅ ñ 漢字", [
            'start_local' => '2026-12-20T18:00',
            'end_local' => '2026-12-20T19:30',
        ]);
        $this->event(102, 'Weekly rosary', 'Every Wednesday.', [
            'start_local' => '2026-12-09T18:00',
            'end_local' => '2026-12-09T18:45',
            'rrule' => 'FREQ=WEEKLY;BYDAY=WE;UNTIL=20270331T180000',
            'exdates' => ['2026-12-23T18:00', '2026-12-30T18:00'],
            'rdates' => ['2026-12-24T18:00'],
            'status_flag' => '',
        ]);
        $this->event(103, 'Feast day', '', [
            'start_local' => '2026-12-25T00:00',
            'all_day' => '1',
            'rrule' => 'FREQ=YEARLY;COUNT=3',
            'status_flag' => 'cancelled',
        ]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['adct_public_posts'], $GLOBALS['adct_public_terms'], $GLOBALS['adct_public_transients']);
        $GLOBALS['adct_publishing_meta'] = [];
    }

    public function testTheFeedParsesCleanlyWithTheExpectedEvents(): void
    {
        $this->wpdb->rows = [['event_id' => '101'], ['event_id' => '102'], ['event_id' => '103']];
        $body = $this->feed()->response()['body'];

        $calendar = $this->parse($body);
        $events = $calendar->select('VEVENT');
        self::assertCount(3, $events);

        [$single, $weekly, $allDay] = $events;
        self::assertSame('adct-event-101@adct.org.za', (string) $single->UID);
        self::assertSame('Parish fête, bring a plate; all welcome', $single->SUMMARY->getValue());
        self::assertSame("Hall opens at 17:30.\nBring chairs, café cups & 50% off; ÆØÅ ñ 漢字", $single->DESCRIPTION->getValue());
        self::assertSame('2026-12-20T18:00:00+02:00', $single->DTSTART->getDateTime()->format('c'));
        self::assertSame('2026-12-20T19:30:00+02:00', $single->DTEND->getDateTime()->format('c'));
        self::assertSame('https://adct.org.za/events/event-101/', (string) $single->URL);
        self::assertFalse(isset($single->RRULE));

        self::assertSame('adct-event-102@adct.org.za', (string) $weekly->UID);
        self::assertSame('FREQ=WEEKLY;BYDAY=WE;UNTIL=20270331T160000Z', (string) $weekly->RRULE, 'A local UNTIL is sent in UTC.');
        self::assertSame('Africa/Johannesburg', (string) $weekly->DTSTART['TZID']);
        self::assertSame(['2026-12-23T18:00:00+02:00', '2026-12-30T18:00:00+02:00'], array_map(
            static fn ($exdate): string => $exdate->getDateTime()->format('c'),
            iterator_to_array($weekly->EXDATE)
        ));
        self::assertSame('2026-12-24T18:00:00+02:00', $weekly->RDATE->getDateTime()->format('c'));
        unset($weekly->RDATE); // sabre expands RDATE instead of RRULE, never both.
        $dates = [];
        foreach ($calendar->expand(new \DateTime('2026-12-01'), new \DateTime('2027-01-08'))->select('VEVENT') as $occurrence) {
            if ((string) $occurrence->UID === 'adct-event-102@adct.org.za') {
                $dates[] = $occurrence->DTSTART->getDateTime()->format('Y-m-d');
            }
        }
        self::assertSame(['2026-12-09', '2026-12-16', '2027-01-06'], $dates, 'EXDATE removes dates from the series.');

        self::assertSame('20261225', (string) $allDay->DTSTART);
        self::assertSame('DATE', (string) $allDay->DTSTART['VALUE']);
        self::assertSame('20261226', (string) $allDay->DTEND, 'An all-day end is exclusive.');
        self::assertSame('FREQ=YEARLY;COUNT=3', (string) $allDay->RRULE);
        self::assertSame('CANCELLED', (string) $allDay->STATUS);
    }

    public function testThePluginsOwnDescriptionInPostContentReachesTheCalendar(): void
    {
        // Published events keep their description in post_content (the excerpt is empty); kses writes & as &amp;.
        $post = $GLOBALS['adct_public_posts'][101];
        $post->post_excerpt = '';
        $post->post_content = 'Tea &amp; cake after Mass.';
        $this->wpdb->rows = [['event_id' => '101']];

        $events = $this->parse($this->feed()->response()['body'])->select('VEVENT');

        self::assertSame('Tea & cake after Mass.', $events[0]->DESCRIPTION->getValue());
    }

    public function testTheWireFormatIsCrlfFoldedAt75OctetsAndEscaped(): void
    {
        $GLOBALS['adct_public_posts'][101]->post_title = str_repeat('Ünïcödé, ', 20);
        $body = $this->feed()->response(null, null, 101)['body'];

        self::assertStringEndsWith("\r\n", $body);
        self::assertSame(0, preg_match('/(?<!\r)\n|\r(?!\n)/', $body), 'Every line ends in CRLF.');
        foreach (explode("\r\n", $body) as $line) {
            self::assertLessThanOrEqual(75, strlen($line), 'A content line exceeds 75 octets: ' . $line);
            self::assertSame(1, preg_match('//u', $line), 'A fold split a multi-byte character.');
        }
        $unfolded = str_replace("\r\n ", '', $body);
        self::assertStringContainsString('SUMMARY:' . str_repeat('Ünïcödé\, ', 19) . "Ünïcödé\\,\r\n", $unfolded);
        self::assertStringContainsString('DESCRIPTION:Hall opens at 17:30.\nBring chairs\, café cups & 50% off\; ÆØÅ', $unfolded);
        self::assertStringContainsString("DTSTAMP:", $unfolded);
        self::assertStringContainsString("BEGIN:VTIMEZONE\r\nTZID:Africa/Johannesburg\r\n", $unfolded);
        self::assertCount(1, $this->parse($body)->select('VEVENT'));
    }

    public function testASingleEventFeedNamesOnlyThatEventAndRefusesFilters(): void
    {
        $body = $this->feed()->response(null, null, 102)['body'];
        $events = $this->parse($body)->select('VEVENT');
        self::assertCount(1, $events);
        self::assertSame('Weekly rosary', $events[0]->SUMMARY->getValue());
        self::assertSame([], $this->wpdb->queries, 'A single-event feed needs no occurrence query.');

        $this->expectException(InvalidArgumentException::class);
        $this->feed()->response('5', null, 102);
    }

    public function testFiltersReachTheQueryAndBadFiltersAreRefused(): void
    {
        $this->wpdb->rows = [['event_id' => '101']];
        $this->feed()->response('12', 'social');
        [$sql, $args] = $this->wpdb->queries[0];
        self::assertStringContainsString('o.parish_id = %d', $sql);
        self::assertStringContainsString('tt.term_id = %d', $sql);
        self::assertSame([12, 'adct_event_type', 7, 501], array_slice($args, 4));
        self::assertSame([], $GLOBALS['adct_public_transients'], 'Filtered feeds are never cached.');

        foreach ([['0', null], ['abc', null], [null, 'Bad Slug'], [null, 'unknown'], [['1'], null]] as [$parish, $type]) {
            try {
                $this->feed()->response($parish, $type);
                self::fail('Accepted a bad filter.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheUnfilteredFeedIsCachedPerGenerationAndDay(): void
    {
        $this->wpdb->rows = [['event_id' => '101']];
        $first = $this->feed()->response();
        self::assertSame('"' . hash('sha256', '0' . '2026-12-06' . $first['body']) . '"', $first['etag']);
        self::assertSame($first, $this->feed()->response());
        self::assertCount(1, $this->wpdb->queries, 'The second read came from the transient.');
        self::assertCount(1, $this->parse($first['body'])->select('VEVENT'));
    }

    public function testAnEventTheRendererRefusesIsAServerErrorNotABadRequest(): void
    {
        $GLOBALS['adct_publishing_meta'][102]['rrule'] = 'FREQ=WEEKLY;WKST=MO';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A published event cannot be rendered');
        $this->feed()->response(null, null, 102);
    }

    public function testTooManyEventsIsRefusedRatherThanTruncated(): void
    {
        $this->wpdb->rows = array_map(static fn (int $id): array => ['event_id' => (string) $id], range(1, 501));

        $this->expectException(RuntimeException::class);
        $this->feed()->response();
    }

    private function feed(): IcsFeed
    {
        return new IcsFeed(new PublicFixedClock('2026-12-06T08:00:00Z'), new PublicFixedGeneration(), new IcsCalendar());
    }

    private function parse(string $body): VCalendar
    {
        $calendar = Reader::read($body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        $problems = array_filter($calendar->validate(), static fn (array $message): bool => $message['level'] >= 2);
        self::assertSame([], array_map(static fn (array $message): string => $message['message'], $problems));

        return $calendar;
    }

    /** @param array<string, mixed> $meta */
    private function event(int $id, string $title, string $excerpt, array $meta): void
    {
        $post = PublicTestDoubles::post($id, $title);
        $post->post_excerpt = $excerpt;
        $GLOBALS['adct_public_posts'][$id] = $post;
        $GLOBALS['adct_publishing_meta'][$id] = $meta;
    }
}
