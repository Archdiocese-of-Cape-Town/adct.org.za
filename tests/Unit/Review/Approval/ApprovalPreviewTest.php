<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Approval;

use ADCT\ParishIntake\Core\Parsing\UnparsedDateTimeCandidate;
use ADCT\ParishIntake\Review\Approval\ApprovalPreview;
use PHPUnit\Framework\TestCase;

final class ApprovalPreviewTest extends TestCase
{
    public function testPreviewUsesJohannesburgDayFirstDates(): void
    {
        self::assertSame('12 October 2026', ApprovalPreview::date('2026-10-12'));
        self::assertSame('12/10/2026', ApprovalPreview::editDate('2026-10-12'));
        self::assertSame('not a date', ApprovalPreview::date('not a date'));
    }

    public function testLongPreviewIsShortenedWithoutBreakingUtf8(): void
    {
        $text = str_repeat('x', 999) . 'é' . str_repeat('y', 50);
        $shortened = ApprovalPreview::shorten($text);
        self::assertSame(1, preg_match('//u', $shortened));
        self::assertStringEndsWith('...', $shortened);
    }

    public function testLinesListTheParishThenFilledFieldsInOrder(): void
    {
        $fields = ['venue' => 'Hall', 'title' => 'Mass', 'event_date' => '2026-10-12', 'event_time' => ' ', 'description' => 7];

        self::assertSame(['Parish: St Mary', 'Event: Mass', 'Date: 12 October 2026', 'Venue: Hall'], ApprovalPreview::lines($fields, 'St Mary'));
        self::assertSame(['Date: 12 October 2026', 'Venue: Hall'], ApprovalPreview::lines($fields, null, ['event_date', 'venue']));
    }

    public function testOnlyUnreadableDateNotesAreDescribed(): void
    {
        $notes = ApprovalPreview::notes(json_encode(['unknown_sender', UnparsedDateTimeCandidate::DATE_REASON . ':32 October 2026', 5]));

        self::assertCount(1, ApprovalPreview::unreadable($notes));
        self::assertSame([], ApprovalPreview::notes('not json'));
    }
}
