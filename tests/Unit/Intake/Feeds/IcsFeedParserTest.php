<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Intake\Feeds\IcsFeedParser;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0031: a Google-style calendar export read into candidate fields in Johannesburg time. */
final class IcsFeedParserTest extends TestCase
{
    /** @var array<string, FeedEvent> by UID (a moved instance gets " (moved)") */
    private array $events = [];
    /** @var array{events: list<FeedEvent>, keys: list<string>, skipped: int} */
    private array $parsed;

    protected function setUp(): void
    {
        $this->parsed = self::parser()->parse((string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/archdiocese-calendar.ics'), self::now(), 4);
        foreach ($this->parsed['events'] as $event) {
            $this->events[$event->uid . (isset($this->events[$event->uid]) ? ' (moved)' : '')] = $event;
        }
    }

    public function testATimedEventWithATzidIsReadAsPlainCappedTextWithItsPlace(): void
    {
        $event = $this->events['chrism-rehearsal-2027@example.test'];
        self::assertSame([
            'title' => 'Fictional choir rehearsal for the Chrism Mass',
            'description' => "All choirs welcome.\nBring your music & a pencil.",
            'event_date' => '2027-01-14',
            'all_day' => false,
            'event_time' => '18:30',
            'event_end_date' => '2027-01-14',
            'event_end_time' => '20:00',
            'venue_text' => 'Fictional Cathedral Hall, 1 Example Street',
            'parish_id' => 4,
            'exdates' => [],
            'rdates' => [],
            'status_flag' => 'scheduled',
            'source_snippet' => 'Fictional choir rehearsal for the Chrism Mass · 14 Jan 2027 18:30 · Fictional Cathedral Hall, 1 Example Street',
        ], $event->fields);
        self::assertSame([], $event->recurrence);
        self::assertSame('2027-01-14 18:00:00', $event->lastEndUtc, 'the end of the 18:30 to 20:00 event');
        self::assertSame(FeedEvent::keyOf('chrism-rehearsal-2027@example.test', ''), $event->key);
        self::assertFalse($event->cancelled);
    }

    public function testUtcTimesMoveToJohannesburgAndAllDayEndsBecomeInclusive(): void
    {
        $breakfast = $this->events['utc-breakfast-2027@example.test']->fields;
        self::assertSame(['2027-01-20', '09:00', '10:00'], [$breakfast['event_date'], $breakfast['event_time'], $breakfast['event_end_time']]);

        $retreat = $this->events['retreat-2027@example.test']->fields;
        self::assertTrue($retreat['all_day']);
        self::assertSame(['2027-02-01', '2027-02-02'], [$retreat['event_date'], $retreat['event_end_date']]);
        self::assertArrayNotHasKey('event_time', $retreat);
    }

    public function testASupportedRuleIsKeptAndItsMovedInstanceBecomesItsOwnItem(): void
    {
        $series = $this->events['weekly-bible-study@example.test'];
        self::assertSame(['rrule' => 'FREQ=WEEKLY;BYDAY=TU'], $series->recurrence, 'a harmless WKST is dropped');
        self::assertEqualsCanonicalizing(['2027-01-12T19:00', '2027-01-26T19:00'], $series->fields['exdates']);

        $moved = $this->events['weekly-bible-study@example.test (moved)'];
        self::assertSame([], $moved->recurrence);
        self::assertSame(['2027-01-26', '19:30'], [$moved->fields['event_date'], $moved->fields['event_time']]);
        self::assertSame(FeedEvent::keyOf('weekly-bible-study@example.test', '20270126T170000Z'), $moved->key);
    }

    public function testARuleTheEventsPageCannotStoreIsExpandedIntoDatesWithANote(): void
    {
        $vigil = $this->events['hourly-vigil@example.test'];
        self::assertSame([], $vigil->recurrence);
        self::assertSame(['2027-01-04', '06:00', '06:30'], [$vigil->fields['event_date'], $vigil->fields['event_time'], $vigil->fields['event_end_time']]);
        self::assertSame(['2027-01-04T18:00', '2027-01-05T06:00', '2027-01-05T18:00'], $vigil->fields['rdates']);
        self::assertStringContainsString('120 days from the 1st of this month', $vigil->notes[0]);
    }

    public function testAnExpandedSeriesKeepsItsHashWithinAMonthAndMovesOnInTheNext(): void
    {
        $ics = self::calendar("BEGIN:VEVENT\r\nUID:twice-daily@example.test\r\nDTSTART;TZID=Africa/Johannesburg:20261201T060000\r\n"
            . "RRULE:FREQ=HOURLY;INTERVAL=12\r\nSUMMARY:Twice daily\r\nEND:VEVENT\r\n");
        $zone = new DateTimeZone('Africa/Johannesburg');
        $hash = static fn (string $day): string => self::parser()->parse($ics, new DateTimeImmutable($day . ' 10:00', $zone), null)['events'][0]->contentHash();

        self::assertSame($hash('2026-12-13'), $hash('2026-12-20'), 'a daily poll must not queue a change every day');
        self::assertNotSame($hash('2026-12-20'), $hash('2027-01-03'));
    }

    public function testCancelledEventsAreFlaggedAndPastOnesAreKeptOnlyAsKeys(): void
    {
        self::assertTrue($this->events['cancelled-synod@example.test']->cancelled);
        self::assertArrayNotHasKey('long-past@example.test', $this->events);
        self::assertContains(FeedEvent::keyOf('long-past@example.test', ''), $this->parsed['keys'], 'an event outside the window must not look vanished');
        self::assertCount(8, $this->parsed['keys']);
        self::assertSame(0, $this->parsed['skipped']);
    }

    public function testFloatingTimesUseTheSiteZoneAndEventsWithoutAUidAreSkipped(): void
    {
        $parsed = self::parser()->parse(self::calendar(
            "BEGIN:VEVENT\r\nUID:floating@example.test\r\nDTSTART:20270110T100000\r\nSUMMARY:<i>Floating</i>\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART:20270110T100000\r\nSUMMARY:No UID\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:far@example.test\r\nDTSTART:20290110T100000Z\r\nSUMMARY:Too far ahead\r\nEND:VEVENT\r\n"
        ), self::now(), null);

        self::assertCount(1, $parsed['events']);
        self::assertSame(1, $parsed['skipped']);
        self::assertCount(2, $parsed['keys']);
        $fields = $parsed['events'][0]->fields;
        self::assertSame(['Floating', '2027-01-10', '10:00'], [$fields['title'], $fields['event_date'], $fields['event_time']]);
        self::assertArrayNotHasKey('parish_id', $fields);
        self::assertSame('2027-01-10 08:00:00', $parsed['events'][0]->lastEndUtc);
    }

    /** A series with no end has no last start (always still ahead); a COUNT or UNTIL series reports its last instance. */
    public function testASeriesReportsWhereItEnds(): void
    {
        $parsed = self::parser()->parse(self::calendar(
            "BEGIN:VEVENT\r\nUID:monthly@example.test\r\nDTSTART;TZID=Africa/Johannesburg:20240105T180000\r\nRRULE:FREQ=MONTHLY;BYMONTHDAY=5\r\nSUMMARY:Monthly\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:ended@example.test\r\nDTSTART;TZID=Africa/Johannesburg:20240105T180000\r\nRRULE:FREQ=WEEKLY;COUNT=3\r\nSUMMARY:Ended\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:daily@example.test\r\nDTSTART;TZID=Africa/Johannesburg:20261201T070000\r\nRRULE:FREQ=DAILY;COUNT=40\r\nSUMMARY:Daily\r\nEND:VEVENT\r\n"
        ), self::now(), null);

        self::assertCount(2, $parsed['events']);
        self::assertNull($parsed['events'][0]->lastEndUtc);
        self::assertSame('2027-01-09 05:00:00', $parsed['events'][1]->lastEndUtc, 'day 40 of a daily series from 1 December');
        self::assertSame('2024-01-05', $parsed['events'][0]->fields['event_date'], 'the series keeps its first date; occurrences expand from it');
        self::assertCount(3, $parsed['keys']);
    }

    /**
     * Review finding: "still ahead" compared the start, so an all-day event on its own day, or a running or
     * multi-day one, counted as over. It is over at the end of its last day (site time) or at its end time.
     */
    public function testAnItemIsOverAtTheEndOfItsLastDayNotAtItsStart(): void
    {
        $parsed = self::parser()->parse(self::calendar(
            "BEGIN:VEVENT\r\nUID:fete@example.test\r\nDTSTART;VALUE=DATE:20261213\r\nDTEND;VALUE=DATE:20261214\r\nSUMMARY:Fete\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:retreat@example.test\r\nDTSTART;VALUE=DATE:20261212\r\nDTEND;VALUE=DATE:20261215\r\nSUMMARY:Retreat\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:open-ended@example.test\r\nDTSTART;VALUE=DATE:20261213\r\nSUMMARY:No end\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:running@example.test\r\nDTSTART;TZID=Africa/Johannesburg:20261213T090000\r\nDTEND;TZID=Africa/Johannesburg:20261213T120000\r\nSUMMARY:Running\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:daily-days@example.test\r\nDTSTART;VALUE=DATE:20261201\r\nRRULE:FREQ=DAILY;COUNT=14\r\nSUMMARY:Novena\r\nEND:VEVENT\r\n"
        ), self::now(), null);
        $end = [];
        foreach ($parsed['events'] as $event) {
            $end[$event->uid] = $event->lastEndUtc;
        }

        // Johannesburg is UTC+2, so local midnight is 22:00 UTC the day before.
        self::assertSame('2026-12-13 22:00:00', $end['fete@example.test'], 'all day on 13 December: over at the end of the 13th, after the 10:00 poll');
        self::assertSame('2026-12-14 22:00:00', $end['retreat@example.test'], 'a three-day retreat is over after its third day');
        self::assertSame('2026-12-13 22:00:00', $end['open-ended@example.test'], 'an all-day event with no end lasts its day');
        self::assertSame('2026-12-13 10:00:00', $end['running@example.test'], 'a timed event ends at its end time');
        self::assertSame('2026-12-14 22:00:00', $end['daily-days@example.test'], 'a series ends with its last day');
    }

    /** Review finding: one unreadable RECURRENCE-ID threw out of parse() and failed the whole calendar. */
    public function testAnUnreadableRecurrenceIdSkipsOnlyThatEvent(): void
    {
        $parsed = self::parser()->parse(self::calendar(
            "BEGIN:VEVENT\r\nUID:good@example.test\r\nDTSTART:20270110T100000Z\r\nSUMMARY:Good\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:series@example.test\r\nDTSTART:20270111T100000Z\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Series\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:series@example.test\r\nRECURRENCE-ID:2026-05-03\r\nDTSTART:20270118T100000Z\r\nSUMMARY:Broken override\r\nEND:VEVENT\r\n"
        ), self::now(), null);

        self::assertSame(['good@example.test', 'series@example.test'], array_map(static fn (FeedEvent $event): string => $event->uid, $parsed['events']));
        self::assertSame(1, $parsed['skipped']);
        self::assertCount(3, $parsed['keys'], 'the unreadable event is still listed, so it does not look vanished');
        self::assertSame(3, count(array_unique($parsed['keys'])));
    }

    /** sabre loops for ever on some rules (found by review), so a rule with parts no parish calendar uses is skipped unread. */
    public function testARuleThatCouldHangTheReaderIsSkippedAtOnce(): void
    {
        $started = microtime(true);
        $parsed = self::parser()->parse(self::calendar(
            "BEGIN:VEVENT\r\nUID:hang-1@example.test\r\nDTSTART:20250102T100000Z\r\nRRULE:FREQ=YEARLY;INTERVAL=400;BYYEARDAY=1;BYDAY=MO\r\nSUMMARY:A\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:hang-2@example.test\r\nDTSTART:20250102T100000Z\r\nRRULE:FREQ=WEEKLY;BYHOUR=25\r\nSUMMARY:B\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:hang-3@example.test\r\nDTSTART:20250102T100000Z\r\nRRULE:FREQ=YEARLY;BYWEEKNO=1;BYDAY=MO\r\nSUMMARY:C\r\nEND:VEVENT\r\n"
        ), self::now(), null);

        self::assertSame([], $parsed['events']);
        self::assertSame(3, $parsed['skipped']);
        self::assertCount(3, $parsed['keys'], 'still listed, so nothing looks vanished');
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testACalendarThatTakesTooLongToReadFailsThePollInsteadOfRunningOutOfTime(): void
    {
        $this->expectExceptionMessage('The calendar took too long to read, so nothing was changed.');
        (new IcsFeedParser(new DateTimeZone('Africa/Johannesburg'), maxSeconds: -1.0))
            ->parse((string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/archdiocese-calendar.ics'), self::now(), 4);
    }

    public function testSomethingThatIsNotACalendarIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        self::parser()->parse("<html>Not found</html>", self::now(), null);
    }

    private static function parser(): IcsFeedParser
    {
        return new IcsFeedParser(new DateTimeZone('Africa/Johannesburg'));
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-13 10:00:00', new DateTimeZone('Africa/Johannesburg'));
    }

    private static function calendar(string $events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n" . $events . "END:VCALENDAR\r\n";
    }
}
