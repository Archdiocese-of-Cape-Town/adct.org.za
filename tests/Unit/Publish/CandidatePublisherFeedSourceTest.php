<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Publish;

use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority;
use ADCT\ParishIntake\Intake\SourceRepository;
use ADCT\ParishIntake\Tests\Unit\Intake\Feeds\FeedDatabase;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Intake/Feeds/FeedDoubles.php';
require_once __DIR__ . '/CandidatePublisherTest.php';

/** ADR 0031: a trusted parish feed's change is re-checked against the live source at publication time. */
final class CandidatePublisherFeedSourceTest extends TestCase
{
    public function testATrustedParishFeedMayPublishAChangeWhenTheAuthorityAllowsIt(): void
    {
        $store = new RecordingPublicationStore($this->feedChange());

        self::assertSame(34, $this->publisher($store, $this->source())->publish(7));
        self::assertSame('source:9', $store->publication->actor);
        self::assertSame('cancelled', $store->publication->details->statusFlag);
    }

    /** @param array<string, mixed> $source @param array<string, mixed> $row */
    #[DataProvider('untrustedFeeds')]
    public function testAnythingButALiveTrustedParishFeedCannotPublish(?array $source, array $row): void
    {
        $store = new RecordingPublicationStore(array_replace($this->feedChange(), $row));

        $this->expectException(DomainException::class);
        try {
            $this->publisher($store, $source)->publish(7);
        } finally {
            self::assertNull($store->publication);
        }
    }

    /** @return iterable<string, array{0: ?array<string, mixed>, 1: array<string, mixed>}> */
    public static function untrustedFeeds(): iterable
    {
        yield 'trust withdrawn' => [self::source(['trusted' => '0']), []];
        yield 'source paused' => [self::source(['status' => 'paused']), []];
        yield 'source deleted' => [null, []];
        yield 'archdiocese-wide feed' => [self::source(['parish_id' => null]), []];
        yield 'another parish' => [self::source(['parish_id' => '5']), []];
        yield 'candidate from another source' => [self::source(), ['source_id' => '8']];
        yield 'brand new event' => [self::source(), ['match_kind' => 'new', 'match_event_id' => null]];
        yield 'an email source' => [self::source(['type' => 'email', 'identifier' => 'office@example.test']), []];
    }

    /** @param array<string, mixed>|null $source */
    private function publisher(RecordingPublicationStore $store, ?array $source): CandidatePublisher
    {
        $database = new FeedDatabase();
        $database->rows['adct_pi_sources'] = $source;

        return new CandidatePublisher(
            $store,
            new EventValidator(new DateTimeZone('Africa/Johannesburg')),
            new VerifiedContactPublicationAuthority(),
            new FakeContactStore(),
            new SourceRepository($database)
        );
    }

    /** @param array<string, mixed> $changes @return array<string, mixed> */
    private static function source(array $changes = []): array
    {
        return array_replace(['id' => '9', 'parish_id' => '3', 'type' => 'ics', 'identifier' => 'https://calendar.example.test/basic.ics',
            'role' => 'monitored', 'status' => 'active', 'trusted' => '1', 'consecutive_failures' => '0'], $changes);
    }

    /** @return array<string, mixed> */
    private function feedChange(): array
    {
        return [
            'id' => '7', 'status' => 'awaiting_approval', 'approved_via' => 'contact_change', 'approved_by' => 'source:9',
            'approved_at' => '2026-12-13 08:00:00', 'match_kind' => 'cancellation', 'match_event_id' => '34',
            'parish_id' => '3', 'source' => 'ics', 'source_id' => '9',
            'fields' => json_encode(['title' => 'Sample event', 'event_date' => '2026-12-20', 'event_time' => '09:00'], JSON_THROW_ON_ERROR),
            'recurrence' => null,
        ];
    }
}
