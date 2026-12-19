<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Events;

use ADCT\ParishIntake\Core\Events\NoticeOverlay;
use PHPUnit\Framework\TestCase;

final class NoticeOverlayTest extends TestCase
{
    private const LIVE = [
        'title' => 'Youth Mass', 'description' => 'Live text.', 'all_day' => false, 'event_type' => '',
        'event_date' => '2026-10-12', 'event_time' => '18:00', 'parish_id' => 3, 'venue_id' => 7,
        'exdates' => [], 'rdates' => [], 'featured' => true, 'status_flag' => 'scheduled',
        'contact' => ['name' => 'Fr Joe', 'email' => 'joe@example.test', 'phone' => ''],
    ];

    public function testACancellationOverlaysNothing(): void
    {
        [$fields, $recurrence] = NoticeOverlay::apply(
            'cancellation', self::LIVE, ['rrule' => 'FREQ=WEEKLY'], ['title' => 'CANCELLED', 'venue_id' => 9, 'event_time' => '07:00'], ['rrule' => 'FREQ=DAILY']
        );

        self::assertSame(self::LIVE, $fields);
        self::assertSame(['rrule' => 'FREQ=WEEKLY'], $recurrence);
    }

    public function testAnUpdateThatStatesNoStatusLeavesTheLiveStatusAlone(): void
    {
        [$fields] = NoticeOverlay::apply('update', ['status_flag' => 'postponed'] + self::LIVE, [], ['title' => 'Youth Mass (new title)'], []);

        self::assertSame('postponed', $fields['status_flag']);
        self::assertSame('Youth Mass (new title)', $fields['title']);
    }

    public function testAPostponementOverlaysTheDateAndTimeOnly(): void
    {
        [$fields] = NoticeOverlay::apply(
            'postponement', self::LIVE, [], ['title' => 'Postponed', 'venue_id' => 9, 'event_date' => '2026-10-19', 'event_time' => '19:00'], []
        );

        self::assertSame('2026-10-19', $fields['event_date']);
        self::assertSame('19:00', $fields['event_time']);
        self::assertSame('Youth Mass', $fields['title']);
        self::assertSame(7, $fields['venue_id']);
    }

    public function testAnUpdateIgnoresEmptyValuesAndAFreeTextContactAndNeverMovesTheParish(): void
    {
        [$fields, $recurrence] = NoticeOverlay::apply(
            'update', self::LIVE, ['rrule' => 'FREQ=WEEKLY'],
            ['title' => ' ', 'description' => '', 'venue_id' => null, 'exdates' => [], 'contact' => 'Ring the office', 'parish_id' => 8],
            []
        );

        self::assertSame(self::LIVE, $fields);
        self::assertSame(['rrule' => 'FREQ=WEEKLY'], $recurrence);
    }

    public function testAnUpdateOverlaysWhatItStatesAndAStatedTimeEndsAllDay(): void
    {
        $live = ['all_day' => true] + self::LIVE;
        unset($live['event_time']);
        [$fields, $recurrence] = NoticeOverlay::apply(
            'update', $live, [], ['venue_id' => 12, 'event_time' => '19:00', 'featured' => false, 'contact' => ['name' => 'A', 'email' => '', 'phone' => '']],
            ['rrule' => 'FREQ=WEEKLY;BYDAY=SU']
        );

        self::assertSame(12, $fields['venue_id']);
        self::assertFalse($fields['all_day']);
        self::assertFalse($fields['featured']);
        self::assertSame('A', $fields['contact']['name']);
        self::assertSame(['rrule' => 'FREQ=WEEKLY;BYDAY=SU'], $recurrence);
    }
}
