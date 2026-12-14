<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review;

use ADCT\ParishIntake\Review\CandidateReview;
use PHPUnit\Framework\TestCase;

/** ADR 0031: the queues say where a calendar or PDF candidate came from, and that nobody confirmed it. */
final class FeedCandidateSentenceTest extends TestCase
{
    public function testCalendarAndPdfCandidatesNameTheirSource(): void
    {
        self::assertSame(
            'From calendar source #7; nobody has confirmed it.',
            CandidateReview::kindSentence(['match_kind' => 'new', 'source' => 'ics', 'source_id' => '7'])
        );
        self::assertSame(
            'A cancellation of published event #5; approving it marks the event cancelled. From calendar source #7; nobody has confirmed it.',
            CandidateReview::kindSentence(['match_kind' => 'cancellation', 'match_event_id' => 5, 'source' => 'ics', 'source_id' => 7])
        );
        self::assertSame(
            'Read from PDF source #8; nobody has confirmed it.',
            CandidateReview::kindSentence(['match_kind' => 'new', 'source' => 'pdf_url', 'source_id' => 8])
        );
    }

    /** ADR 0033: a web feed candidate says whether the parish said yes to "found on X". */
    public function testWebFeedCandidatesSayWhetherTheParishConfirmedThem(): void
    {
        self::assertSame(
            'Found on web feed source #9; the parish confirmed it (office@example.test).',
            CandidateReview::kindSentence(['match_kind' => 'new', 'source' => 'rss', 'source_id' => '9', 'confirmed_by' => 'office@example.test'])
        );
        self::assertSame(
            'Found on web feed source #9; nobody has confirmed it.',
            CandidateReview::kindSentence(['match_kind' => 'new', 'source' => 'rss', 'source_id' => 9])
        );
    }
}
