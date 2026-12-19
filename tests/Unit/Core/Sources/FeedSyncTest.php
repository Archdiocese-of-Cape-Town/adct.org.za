<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Sources;

use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\FeedSync;
use PHPUnit\Framework\TestCase;

/** ADR 0031: what a calendar item does to the review queue. */
final class FeedSyncTest extends TestCase
{
    public function testANewItemBecomesANewCandidateAndANewCancelledOneIsIgnored(): void
    {
        self::assertSame([FeedSync::CREATE, 'new'], FeedSync::decide(self::event(), null));
        self::assertSame([FeedSync::FORGET, 'new'], FeedSync::decide(self::event(cancelled: true), null));
    }

    public function testAnUnchangedItemOnlyTouchesAndAGoneOneStaysGone(): void
    {
        $event = self::event();
        self::assertSame([FeedSync::TOUCH, ''], FeedSync::decide($event, self::item($event->contentHash())));
        self::assertSame([FeedSync::TOUCH, ''], FeedSync::decide(null, self::item('x', status: 'gone', eventId: 9)));
    }

    public function testAChangeRevisesAnOpenCandidateOrQueuesAChangeToThePublishedEvent(): void
    {
        $changed = self::event('Later title');
        self::assertSame([FeedSync::REVISE, 'new'], FeedSync::decide($changed, self::item('old', open: true)));
        self::assertSame([FeedSync::CREATE, 'new'], FeedSync::decide($changed, self::item('old')), 'a rejected item may be proposed again once it changes');
        self::assertSame([FeedSync::CREATE, 'update'], FeedSync::decide($changed, self::item('old', eventId: 9)));
        self::assertSame([FeedSync::REVISE, 'update'], FeedSync::decide($changed, self::item('old', eventId: 9, open: true)));
        self::assertSame([FeedSync::CREATE, 'update'], FeedSync::decide($changed, self::item('old', status: 'gone', eventId: 9)), 'an event back in the feed is a change');
    }

    public function testCancelledOrVanishedItemsAskToCancelOnlyWhatWasPublishedAndIsStillAhead(): void
    {
        $cancelled = self::event(cancelled: true);
        self::assertSame([FeedSync::CREATE, 'cancellation'], FeedSync::decide($cancelled, self::item('old', eventId: 9)));
        self::assertSame([FeedSync::REVISE, 'cancellation'], FeedSync::decide($cancelled, self::item('old', eventId: 9, open: true)));
        self::assertSame([FeedSync::WITHDRAW, 'new'], FeedSync::decide($cancelled, self::item('old', open: true)));
        self::assertSame([FeedSync::FORGET, 'new'], FeedSync::decide($cancelled, self::item('old')));
        self::assertSame([FeedSync::CREATE, 'cancellation'], FeedSync::decide(null, self::item('old', eventId: 9), true));
        self::assertSame([FeedSync::FORGET, 'cancellation'], FeedSync::decide(null, self::item('old', eventId: 9), false), 'a past event that drops off the feed stays as it was');
        self::assertSame([FeedSync::WITHDRAW, 'new'], FeedSync::decide(null, self::item('old', open: true), false));
        self::assertSame([FeedSync::FORGET, 'cancellation'], FeedSync::decide($cancelled, self::item('old', eventId: 9), false), 'a past event marked cancelled is not put to review');
    }

    /** Review finding: an approved candidate whose publish failed must not be given a second candidate when the feed changes. */
    public function testAChangeWaitsForAnApprovedCandidateThatIsNotPublishedYet(): void
    {
        $changed = self::event('Later title');
        self::assertSame([FeedSync::HOLD, ''], FeedSync::decide($changed, self::item('old', pending: true)));
        self::assertSame([FeedSync::HOLD, ''], FeedSync::decide($changed, self::item('old', eventId: 9, pending: true)));
        self::assertSame([FeedSync::HOLD, ''], FeedSync::decide(null, self::item('old', pending: true)), 'a removal waits too, so the event that goes live is still withdrawn');
        self::assertSame([FeedSync::HOLD, ''], FeedSync::decide(self::event(cancelled: true), self::item('old', pending: true)));
        $event = self::event();
        self::assertSame([FeedSync::TOUCH, ''], FeedSync::decide($event, self::item($event->contentHash(), pending: true)), 'nothing changed, nothing to hold');
    }

    public function testTheContentHashIgnoresSequenceButSeesTheCancelledFlagAndFields(): void
    {
        $base = self::event();
        self::assertSame($base->contentHash(), (new FeedEvent('k', 'u', 7, false, $base->fields, [], null))->contentHash());
        self::assertNotSame($base->contentHash(), self::event(cancelled: true)->contentHash());
        self::assertNotSame($base->contentHash(), self::event('Other')->contentHash());
        self::assertSame(FeedEvent::keyOf('a', ''), hash('sha256', 'a|'));
    }

    public function testFeedTextIsPlainCappedAndFreeOfMarkup(): void
    {
        self::assertSame('Bring music & a pencil.', FeedEvent::plainText("<b>Bring</b>\tmusic &amp; a <script>x</script>pencil.", 100));
        self::assertSame("Line one\nLine two", FeedEvent::plainText('Line one<br>Line two', 100, true));
        self::assertSame('abc', FeedEvent::plainText('abcdef', 3));
        self::assertSame('a b', FeedEvent::plainText("a\x01b", 10));
    }

    private static function event(string $title = 'Choir rehearsal', bool $cancelled = false): FeedEvent
    {
        return new FeedEvent('key', 'uid@example.test', 0, $cancelled, ['title' => $title, 'event_date' => '2027-01-14'], [], '2027-01-14 16:30:00');
    }

    /** @return array{content_hash: string, status: string, event_id: int|null, open: bool, pending: bool} */
    private static function item(string $hash, string $status = 'active', ?int $eventId = null, bool $open = false, bool $pending = false): array
    {
        return ['content_hash' => $hash, 'status' => $status, 'event_id' => $eventId, 'open' => $open, 'pending' => $pending];
    }

    public function testAPdfFingerprintIgnoresCaseAndSpacingButNotDateOrTime(): void
    {
        $base = ['title' => 'Youth Mass', 'event_date' => '2027-02-07', 'event_time' => '10:00'];

        self::assertSame(FeedSync::pdfFingerprint($base), FeedSync::pdfFingerprint(['title' => ' youth  MASS '] + $base));
        self::assertNotSame(FeedSync::pdfFingerprint($base), FeedSync::pdfFingerprint(['event_date' => '2027-02-14'] + $base));
        self::assertNotSame(FeedSync::pdfFingerprint($base), FeedSync::pdfFingerprint(['event_time' => '11:00'] + $base));
    }
}
