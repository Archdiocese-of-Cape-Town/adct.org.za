<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Approval;

use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Parsing\UnparsedDateTimeCandidate;
use ADCT\ParishIntake\Review\Approval\ApprovalPreview;
use DateTimeImmutable;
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

    /** ADR 0032: approval emails, reminders and the link page say which values the AI supplied. */
    public function testLinesMarkTheFieldsTheAiFilledIn(): void
    {
        $fields = ['title' => 'Mass', 'event_date' => '2026-10-12', 'venue' => 'Hall', 'ai_fields_filled' => ['event_date', 'venue']];

        self::assertSame(
            ['Event: Mass', 'Date (filled in by AI, please check): 12 October 2026', 'Venue (filled in by AI, please check): Hall'],
            ApprovalPreview::lines($fields, null)
        );
    }

    /** #226: one rendering of the sender for the notice, the reminder and the link page. */
    public function testTheSenderIsAnAddressWithABoundedOneLineName(): void
    {
        self::assertSame('Submitted by: office@example.test (Parish Office)', ApprovalPreview::submittedBy(' Office@Example.test ', 'Parish Office'));
        self::assertSame('Submitted by: Unknown (no name supplied)', ApprovalPreview::submittedBy(null, " \r\n "));
        self::assertSame('Submitted by: not an address (no name supplied)', ApprovalPreview::submittedBy('not an address', null));
        self::assertSame(
            'Submitted by: office@example.test (Parish Office)',
            ApprovalPreview::submittedBy('office@example.test', "Parish Office\r\nSubmitted by: someone-else@example.test")
        );
        self::assertLessThan(1100, strlen(ApprovalPreview::submittedBy('office@example.test', str_repeat('x', 5000))));
    }

    /** Intake stores the address as the name for an address-only header; that is not a separate name. */
    public function testANameThatOnlyRepeatsTheAddressIsNotShownAsAName(): void
    {
        self::assertSame(
            'Submitted by: office@example.test (no name supplied)',
            ApprovalPreview::submittedBy(' Office@Example.test ', ' office@example.test ')
        );

        $message = (new RawMessageInspector())->inspect(
            "From: office@example.test\r\nSubject: Example\r\n\r\nAn invented notice.",
            new DateTimeImmutable('2026-10-01T00:00:00+00:00')
        );
        self::assertSame(
            'Submitted by: office@example.test (no name supplied)',
            ApprovalPreview::submittedBy($message->senderEmail, $message->senderName)
        );
    }

    public function testOnlyUnreadableDateNotesAreDescribed(): void
    {
        $notes = ApprovalPreview::notes(json_encode(['unknown_sender', UnparsedDateTimeCandidate::DATE_REASON . ':32 October 2026', 5]));

        self::assertCount(1, ApprovalPreview::unreadable($notes));
        self::assertSame([], ApprovalPreview::notes('not json'));
    }
}
