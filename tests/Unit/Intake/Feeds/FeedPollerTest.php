<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

require_once __DIR__ . '/FeedDoubles.php';

use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\FeedSync;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Http\HttpResponse;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\Feeds\FeedPoller;
use ADCT\ParishIntake\Intake\Feeds\IcsFeedParser;
use ADCT\ParishIntake\Intake\SourceRepository;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0031: a bounded conditional fetch, then UID sync (ICS) or a fresh parse (PDF), all into review. */
final class FeedPollerTest extends TestCase
{
    private FeedDatabase $database;
    private RecordingFeedStore $store;
    /** @var list<int> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->database = new FeedDatabase();
        $this->store = new RecordingFeedStore();
    }

    public function testANewCalendarQueuesEachUpcomingEventAndSavesItsValidators(): void
    {
        $http = new FakeFeedHttp([new HttpResponse(200, self::fixture(), ['etag' => '"v1"', 'last-modified' => 'Sun, 13 Dec 2026 08:00:00 GMT'])]);

        self::assertSame(6, $this->poller($http)->poll(self::source()));

        self::assertSame(['url' => 'https://calendar.example.test/basic.ics', 'headers' => [], 'max' => FeedPoller::ICS_MAX_BYTES], $http->requests[0]);
        // Six upcoming events; the synod was already cancelled, so it is only remembered.
        self::assertSame([...array_fill(0, 6, FeedSync::CREATE), FeedSync::FORGET], array_column($this->store->applied, 'action'));
        self::assertSame(array_fill(0, 7, 'new'), array_column($this->store->applied, 'kind'));
        self::assertNotContains(true, array_column($this->store->applied, 'approve'));
        $checkpoint = $this->savedCheckpoint();
        self::assertSame(['etag' => '"v1"', 'last_modified' => 'Sun, 13 Dec 2026 08:00:00 GMT', 'hash' => hash('sha256', self::fixture())], $checkpoint);
    }

    public function testAnUnchangedFileOrA304DoesNothingAndSendsTheValidators(): void
    {
        $this->database->rows['SELECT checkpoint'] = ['checkpoint' => json_encode(['etag' => '"v1"', 'last_modified' => 'X', 'hash' => hash('sha256', self::fixture())])];
        $http = new FakeFeedHttp([new HttpResponse(304, ''), new HttpResponse(200, self::fixture(), ['etag' => '"v2"'])]);
        $poller = $this->poller($http);

        self::assertSame(0, $poller->poll(self::source()));
        self::assertSame(['If-None-Match' => '"v1"', 'If-Modified-Since' => 'X'], $http->requests[0]['headers']);
        self::assertSame([], $this->database->writes, 'a 304 changes nothing');
        self::assertSame(0, $poller->poll(self::source()));
        self::assertSame([], $this->store->applied);
        self::assertSame('"v2"', $this->savedCheckpoint()['etag']);
    }

    public function testAVanishedPublishedEventStillAheadAsksForCancellationAndAPastOneIsLeftAlone(): void
    {
        $this->store->items = [
            'ahead' => ['id' => 1, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 40, 'open' => false, 'candidate_id' => 7, 'last_start_at' => '2027-03-01 08:00:00'],
            'past' => ['id' => 2, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 41, 'open' => false, 'candidate_id' => 8, 'last_start_at' => '2026-11-01 08:00:00'],
        ];
        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture())]))->poll(self::source());

        $byKey = array_column($this->store->applied, null, 'key');
        self::assertSame([FeedSync::CREATE, 'cancellation'], [$byKey['ahead']['action'], $byKey['ahead']['kind']]);
        self::assertNull($byKey['ahead']['event']);
        self::assertSame(FeedSync::FORGET, $byKey['past']['action']);
    }

    /** Review finding: a published daily series (no end, so no last start) that drops off the feed asks for a cancellation. */
    public function testAVanishedSeriesWithNoEndAsksForCancellationAndOneThatHasEndedDoesNot(): void
    {
        $this->store->items = [
            'daily' => ['id' => 1, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 40, 'open' => false, 'candidate_id' => 7, 'last_start_at' => null],
            'ended' => ['id' => 2, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 41, 'open' => false, 'candidate_id' => 8, 'last_start_at' => '2026-12-01 05:00:00'],
        ];
        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture())]))->poll(self::source());

        $byKey = array_column($this->store->applied, null, 'key');
        self::assertSame([FeedSync::CREATE, 'cancellation'], [$byKey['daily']['action'], $byKey['daily']['kind']]);
        self::assertSame(FeedSync::FORGET, $byKey['ended']['action']);
    }

    /**
     * Review finding: an all-day event counted as past from its own midnight, so deleting it that morning asked
     * for no cancellation and the public page kept showing it.
     */
    public function testAnAllDayEventDeletedOnItsOwnDayStillAsksForCancellation(): void
    {
        $parser = new IcsFeedParser(new DateTimeZone('Africa/Johannesburg'));
        $fete = $parser->parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:fete@example.test\r\nDTSTART;VALUE=DATE:20261213\r\nDTEND;VALUE=DATE:20261214\r\nSUMMARY:Parish fete\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", (new FeedClock())->now(), 4)['events'][0];
        $yesterday = $parser->parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:old@example.test\r\nDTSTART;VALUE=DATE:20261212\r\nSUMMARY:Yesterday\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", (new FeedClock())->now()->modify('-1 day'), 4)['events'][0];
        $this->store->items = [
            'fete' => ['id' => 1, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 40, 'open' => false, 'candidate_id' => 7, 'last_start_at' => $fete->lastEndUtc],
            'yesterday' => ['id' => 2, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 41, 'open' => false, 'candidate_id' => 8, 'last_start_at' => $yesterday->lastEndUtc],
        ];

        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture())]))->poll(self::source());

        $byKey = array_column($this->store->applied, null, 'key');
        self::assertSame([FeedSync::CREATE, 'cancellation'], [$byKey['fete']['action'], $byKey['fete']['kind']]);
        self::assertSame(FeedSync::FORGET, $byKey['yesterday']['action'], 'an event that ended yesterday is left alone');
    }

    /** Review finding: a change to an item whose approved candidate failed to publish queued a second candidate. */
    public function testAChangeToAnItemWithAnApprovedUnpublishedCandidateWaitsAndLeavesThePollUnfinished(): void
    {
        $changed = (new IcsFeedParser(new DateTimeZone('Africa/Johannesburg')))->parse(self::fixture(), (new FeedClock())->now(), 4)['events'][0];
        $this->store->items = [$changed->key => ['id' => 1, 'content_hash' => 'older', 'status' => 'active', 'event_id' => null, 'open' => false, 'pending' => true, 'candidate_id' => 7, 'last_start_at' => null]];

        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture(), ['etag' => '"v1"'])]))->poll(self::source());

        self::assertNotContains($changed->key, array_column($this->store->applied, 'key'), 'no second candidate for the same item');
        self::assertSame(['etag' => '', 'last_modified' => '', 'hash' => ''], $this->savedCheckpoint(), 'the old hash is kept, so the next poll looks at the change again');
        self::assertSame(true, $this->store->lookups[0]['includeLive']);
        self::assertContains($changed->key, $this->store->lookups[0]['keys']);
    }

    public function testACalendarThatSuddenlyListsNothingCancelsNothing(): void
    {
        $this->store->items = ['a' => ['id' => 1, 'content_hash' => 'h', 'status' => 'active', 'event_id' => 40, 'open' => false, 'candidate_id' => 7, 'last_start_at' => null]];

        try {
            $this->poller(new FakeFeedHttp([new HttpResponse(200, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n")]))->poll(self::source());
            self::fail('An empty calendar was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('nothing was changed or cancelled', $failure->getMessage());
        }
        self::assertSame([], $this->store->applied);
        self::assertSame([], $this->database->writes, 'the old hash is kept so the next poll tries again');
    }

    public function testATrustedFeedsChangeIsPutToTheAuthorityAndPublishedOnlyWhenItSaysYes(): void
    {
        $changed = (new IcsFeedParser(new DateTimeZone('Africa/Johannesburg')))->parse(self::fixture(), (new FeedClock())->now(), 4)['events'][0];
        $this->store->items = [$changed->key => ['id' => 1, 'content_hash' => 'older', 'status' => 'active', 'event_id' => 40, 'open' => false, 'candidate_id' => 7, 'last_start_at' => null]];
        $yes = new class implements PublicationAuthorityInterface {
            /** @var list<array{array<string, mixed>, SenderLookupResult}> */
            public array $asked = [];

            public function allowsContactChange(array $row, SenderLookupResult $sender): bool
            {
                $this->asked[] = [$row, $sender];

                return true;
            }
        };

        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture())]), $yes)->poll(self::source(trusted: true));
        $change = array_values(array_filter($this->store->applied, static fn (array $call): bool => $call['kind'] === 'update'))[0];
        self::assertTrue($change['approve']);
        self::assertSame([501], $this->published);
        self::assertSame(['parish_id' => 4, 'match_kind' => 'update', 'match_event_id' => 40, 'source' => 'ics'], $yes->asked[0][0]);
        self::assertSame('source:12', $yes->asked[0][1]->email);
        self::assertNotContains(true, array_column(array_filter($this->store->applied, static fn (array $call): bool => $call['kind'] === 'new'), 'approve'), 'new events are always reviewed');

        $this->store->applied = [];
        $this->published = [];
        $this->poller(new FakeFeedHttp([new HttpResponse(200, self::fixture())]))->poll(self::source(trusted: true));
        self::assertNotContains(true, array_column($this->store->applied, 'approve'), 'the shipped authority says review');
        self::assertSame([], $this->published);
    }

    public function testHttpErrorsAndFetchFailuresBecomeSourceErrors(): void
    {
        foreach ([[new HttpResponse(500, 'oops'), 'HTTP 500'], [new RuntimeException('Only https addresses are fetched.'), 'Only https']] as [$reply, $message]) {
            try {
                $this->poller(new FakeFeedHttp([$reply]))->poll(self::source());
                self::fail('A failed fetch was accepted.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }
    }

    public function testANewPdfIsReadParsedAndQueuedForTheSourcesParish(): void
    {
        $pdf = new FakePdfText(PdfExtractionResult::extracted("Parish notices\n\nYouth Mass on Sunday 10 January 2027 at 18:00 in the church hall.", 1));
        $http = new FakeFeedHttp([new HttpResponse(200, '%PDF-1.7 fictional')]);

        $count = $this->poller($http, pdf: $pdf)->poll(self::source(SourceType::PDF_URL));

        self::assertSame('%PDF-1.7 fictional', $pdf->read);
        self::assertSame(FeedPoller::PDF_MAX_BYTES, $http->requests[0]['max']);
        self::assertCount(1, $this->store->pdf);
        self::assertSame($count, count($this->store->pdf[0]['rows']));
        self::assertGreaterThan(0, $count);
        self::assertSame(hash('sha256', '%PDF-1.7 fictional'), $this->store->pdf[0]['hash']);
        self::assertStringContainsString('Youth Mass', (string) $this->store->pdf[0]['rows'][0]['fields']);
    }

    public function testAPdfSourceThatIsNotAPdfOrHasNoTextOrNoEventsFails(): void
    {
        foreach ([
            ['<html>', PdfExtractionResult::extracted('x', 1), 'did not return a PDF'],
            ['%PDF-1.4', PdfExtractionResult::noTextLayer(1), 'no selectable text layer'],
            ['%PDF-1.4', PdfExtractionResult::extracted('Sick list: John, Mary', 1), 'no events were found'],
        ] as [$body, $result, $message]) {
            try {
                $this->poller(new FakeFeedHttp([new HttpResponse(200, $body)]), pdf: new FakePdfText($result))->poll(self::source(SourceType::PDF_URL));
                self::fail('A bad PDF was accepted.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }
        self::assertSame([], $this->store->pdf);
    }

    private function poller(FakeFeedHttp $http, ?PublicationAuthorityInterface $authority = null, ?FakePdfText $pdf = null): FeedPoller
    {
        $clock = new FeedClock();

        return new FeedPoller(
            $http,
            new SourceRepository($this->database, $clock),
            $this->store,
            new IcsFeedParser(new DateTimeZone('Africa/Johannesburg')),
            $pdf ?? new FakePdfText(PdfExtractionResult::failed('unused')),
            new EventCandidateStore(new EventCandidateRepository($this->database)),
            static fn () => (new PipelineFactory($clock))->create(),
            $authority ?? new ReviewRequiredPublicationAuthority(),
            function (int $id): void {
                $this->published[] = $id;
            },
            $clock
        );
    }

    /** @return array<string, mixed> */
    private function savedCheckpoint(): array
    {
        $update = $this->database->writesLike('UPDATE wp_adct_pi_sources SET `checkpoint`')[0] ?? self::fail('No checkpoint was saved.');
        self::assertSame(1, preg_match("/`checkpoint` = '(.*?)', `updated_at`/", $update, $match));

        return json_decode(stripslashes($match[1]), true);
    }

    private static function source(string $type = SourceType::ICS, bool $trusted = false): Source
    {
        return new Source(12, 4, $type, $type === SourceType::ICS ? 'https://calendar.example.test/basic.ics' : 'https://parish.example.test/monthly.pdf', trusted: $trusted);
    }

    private static function fixture(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/archdiocese-calendar.ics');
    }

    public function testAPollStopsAfterItsWriteBudgetAndKeepsTheOldHashSoTheNextOneCarriesOn(): void
    {
        $events = '';
        for ($i = 0; $i < FeedPoller::MAX_CHANGES + 5; ++$i) {
            $events .= "BEGIN:VEVENT\r\nUID:e{$i}@example.test\r\nDTSTART:20270110T100000Z\r\nSUMMARY:Event {$i}\r\nEND:VEVENT\r\n";
        }
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $events . "END:VCALENDAR\r\n";

        self::assertSame(FeedPoller::MAX_CHANGES, $this->poller(new FakeFeedHttp([new HttpResponse(200, $body, ['etag' => '"big"'])]))->poll(self::source()));
        self::assertSame(['etag' => '', 'last_modified' => '', 'hash' => ''], $this->savedCheckpoint());
    }
}
