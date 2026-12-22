<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

require_once __DIR__ . '/FeedDoubles.php';

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Intake\Feeds\FeedPoller;
use ADCT\ParishIntake\Intake\Feeds\SourcePollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\SourceHealthRecorder;
use ADCT\ParishIntake\Intake\SourceHealthState;
use ADCT\ParishIntake\Intake\SourceRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0031: one due feed per step; a failure is recorded on that source and the job moves on. */
final class SourcePollingJobTest extends TestCase
{
    public function testEachDueFeedIsPolledOnceAndItsHealthRecorded(): void
    {
        $database = new FeedDatabase();
        $database->results['type IN'] = [['id' => '12']];
        $database->rows['WHERE id = 12'] = self::row(12);
        $health = new SourcePollingHealth();
        $poller = new SourcePollingFakePoller(['12' => 3]);
        $job = new SourcePollingJob(new SourceRepository($database, new FeedClock()), $poller, new SourceHealthRecorder($health, new FeedClock()), new FeedClock());
        $job->beginRun();

        $step = $job->processNext(null);

        self::assertSame('12', $step?->checkpoint());
        self::assertFalse($step->isComplete());
        self::assertSame([12], $poller->polled);
        self::assertSame(0, $health->states[12]->consecutiveFailures);
        self::assertSame('2026-12-13 08:00:00', $health->states[12]->lastItemAt, 'new items move the last-item time');
        self::assertSame('poll_sources', $job->id());
    }

    public function testAFailingFeedIsRecordedWithoutStoppingTheJobAndTheRunEndsWhenNoneIsDue(): void
    {
        $database = new FeedDatabase();
        $database->results['WHERE id > 0 AND type IN'] = [['id' => '12']];
        $database->rows['WHERE id = 12'] = self::row(12);
        $health = new SourcePollingHealth();
        $poller = new SourcePollingFakePoller(['12' => new RuntimeException('The server answered HTTP 404.')]);
        $job = new SourcePollingJob(new SourceRepository($database, new FeedClock()), $poller, new SourceHealthRecorder($health, new FeedClock()), new FeedClock());

        self::assertSame('12', $job->processNext(null)?->checkpoint());
        self::assertSame(1, $health->states[12]->consecutiveFailures);
        self::assertSame('The server answered HTTP 404.', $health->states[12]->lastError);

        $done = $job->processNext('12');
        self::assertTrue($done?->isComplete());
        self::assertNull($done->checkpoint());
        $database->results = [];
        self::assertNull($job->processNext(null), 'nothing due at all');
    }

    /** ADR 0033: web feeds are polled too; Facebook and WhatsApp sources never are (their adapters are disabled). */
    public function testOnlyActiveOrUnreliableCalendarPdfAndWebFeedSourcesPastTheirIntervalAreDue(): void
    {
        $database = new FeedDatabase();
        self::assertSame([], (new SourceRepository($database, new FeedClock()))->findDueFeedIds(5, 1));
        $read = $database->reads[0];

        foreach ([
            "id > 5 AND type IN ('ics', 'pdf_url', 'rss') AND status IN ('active', 'unreliable')",
            "last_checked_at IS NULL OR last_checked_at <= DATE_SUB('2026-12-13 08:00:00', INTERVAL COALESCE(poll_interval_minutes, 1440) MINUTE)",
            'ORDER BY id ASC LIMIT 1',
        ] as $fragment) {
            self::assertStringContainsString($fragment, $read);
        }
    }

    /** An older http:// feed still loads; its fetch fails and is recorded, and the job moves on to the next source. */
    public function testAStoredHttpFeedLoadsAndItsFailureIsRecordedOnIt(): void
    {
        $source = (new SourceRepository(self::database(['identifier' => 'http://calendar.example.test/old.ics'])))->findSource(12);
        self::assertSame('http://calendar.example.test/old.ics', $source?->identifier);

        $database = self::database(['identifier' => 'http://calendar.example.test/old.ics']);
        $health = new SourcePollingHealth();
        $poller = new SourcePollingFakePoller(['12' => new RuntimeException('Only https addresses are fetched.')]);
        $job = new SourcePollingJob(new SourceRepository($database, new FeedClock()), $poller, new SourceHealthRecorder($health, new FeedClock()), new FeedClock());

        self::assertSame('12', $job->processNext(null)?->checkpoint());
        self::assertSame('Only https addresses are fetched.', $health->states[12]->lastError);
    }

    /** A poll that kills the request leaves its source checked (no longer due) with a note, so it blocks nothing. */
    public function testASourceIsMarkedCheckedWithANoteBeforeItIsPolled(): void
    {
        $health = new SourcePollingHealth();
        $poller = new SourcePollingDyingPoller($health);
        $job = new SourcePollingJob(new SourceRepository(self::database([]), new FeedClock()), $poller, new SourceHealthRecorder($health, new FeedClock()), new FeedClock());

        $job->processNext(null);

        self::assertSame(SourcePollingJob::UNFINISHED, $poller->seen?->lastError);
        self::assertSame('2026-12-13 08:00:00', $poller->seen->lastCheckedAt);
        self::assertSame(0, $poller->seen->consecutiveFailures);
        self::assertNull($health->states[12]->lastError, 'a poll that finishes clears the note');
    }

    public function testARowThatNoLongerLoadsIsRecordedOnItsSourceAndSkipped(): void
    {
        $database = self::database(['type' => 'retired_type']);
        $health = new SourcePollingHealth();
        $poller = new SourcePollingFakePoller([]);
        $job = new SourcePollingJob(new SourceRepository($database, new FeedClock()), $poller, new SourceHealthRecorder($health, new FeedClock()), new FeedClock());

        self::assertSame('12', $job->processNext(null)?->checkpoint(), 'the checkpoint moves past the bad row');
        self::assertSame([], $poller->polled);
        self::assertSame('A stored source has invalid registry data.', $health->states[12]->lastError);
        self::assertSame(1, $health->states[12]->consecutiveFailures);
    }

    /** @param array<string, string> $changes */
    private static function database(array $changes): FeedDatabase
    {
        $database = new FeedDatabase();
        $database->results['WHERE id > 0 AND type IN'] = [['id' => '12']];
        $database->rows['WHERE id = 12'] = array_merge(self::row(12), $changes);

        return $database;
    }

    /** @return array<string, mixed> */
    private static function row(int $id): array
    {
        return ['id' => (string) $id, 'parish_id' => '4', 'type' => 'ics', 'identifier' => 'https://calendar.example.test/basic.ics', 'role' => 'monitored',
            'status' => 'active', 'trusted' => '0', 'poll_interval_minutes' => '1440', 'consecutive_failures' => '0'];
    }
}

final class SourcePollingFakePoller extends FeedPoller
{
    /** @var list<int> */
    public array $polled = [];

    /** @param array<string, int|RuntimeException> $outcomes */
    public function __construct(private array $outcomes)
    {
    }

    public function poll(Source $source): int
    {
        $this->polled[] = $source->id;
        $outcome = $this->outcomes[(string) $source->id];
        if ($outcome instanceof RuntimeException) {
            throw $outcome;
        }

        return $outcome;
    }
}

final class SourcePollingDyingPoller extends FeedPoller
{
    public ?SourceHealthState $seen = null;

    public function __construct(private readonly SourcePollingHealth $health)
    {
    }

    public function poll(Source $source): int
    {
        $this->seen = $this->health->states[$source->id];

        return 0;
    }
}

final class SourcePollingHealth extends MailboxRepository
{
    /** @var array<int, SourceHealthState> */
    public array $states = [];

    public function __construct()
    {
    }

    public function findHealth(int $sourceId): ?SourceHealthState
    {
        return $this->states[$sourceId] ??= new SourceHealthState(SourceStatus::ACTIVE, null, null, null, 0, null);
    }

    public function saveHealthIfUnchanged(int $sourceId, SourceHealthState $expected, SourceHealthState $replacement, string $updatedAt): bool
    {
        $this->states[$sourceId] = $replacement;

        return true;
    }
}
