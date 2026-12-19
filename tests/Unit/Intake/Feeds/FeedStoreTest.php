<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

require_once __DIR__ . '/FeedDoubles.php';

use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\FeedSync;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Intake\Feeds\FeedStore;
use ADCT\ParishIntake\Tests\Unit\Confirm\RecordingAudit;
use PHPUnit\Framework\TestCase;

/** ADR 0031: what a feed item writes: one awaiting-approval candidate, its item row and an audit row, in one transaction. */
final class FeedStoreTest extends TestCase
{
    private const NOW = '2026-12-13 08:00:00';

    private FeedDatabase $database;
    private RecordingAudit $audit;

    protected function setUp(): void
    {
        $this->database = new FeedDatabase();
        $this->audit = new RecordingAudit();
    }

    public function testItemsJoinTheirCandidateAndOnlyALivePublishedEvent(): void
    {
        $this->database->results['FROM wp_adct_pi_source_items i'] = [
            ['id' => '1', 'item_key' => 'k1', 'content_hash' => 'h', 'status' => 'active', 'candidate_id' => '7', 'last_start_at' => '2027-01-01 10:00:00', 'event_id' => null, 'open' => '1', 'live_event' => null],
            ['id' => '2', 'item_key' => 'k2', 'content_hash' => 'h', 'status' => 'gone', 'candidate_id' => null, 'last_start_at' => null, 'event_id' => '40', 'open' => '0', 'live_event' => '40'],
        ];
        $items = $this->store()->items(12, ['k1', 'k2']);

        self::assertSame(['id' => 1, 'content_hash' => 'h', 'status' => 'active', 'event_id' => null, 'open' => true, 'pending' => false, 'candidate_id' => 7, 'last_start_at' => '2027-01-01 10:00:00'], $items['k1']);
        self::assertSame(40, $items['k2']['event_id']);
        self::assertNull($items['k2']['candidate_id']);
    }

    /** Review finding: the oldest 10000 rows were loaded, so a source past that count lost its newest items and failed on a duplicate key. */
    public function testItemsAreLookedUpByTheKeysInTheFeedNotByAnOldestFirstCap(): void
    {
        $this->database->results['FROM wp_adct_pi_source_items i'] = [
            ['id' => '90000', 'item_key' => 'newest', 'content_hash' => 'h', 'status' => 'active', 'candidate_id' => null, 'last_start_at' => null, 'event_id' => null, 'open' => '0', 'live_event' => null],
        ];
        $items = $this->store()->items(12, ['newest', 'older']);

        self::assertArrayHasKey('newest', $items);
        $query = $this->database->reads[0];
        self::assertStringContainsString("i.item_key IN ('newest', 'older')", $query);
        self::assertStringNotContainsString('LIMIT', $query);
        self::assertCount(1, $this->database->reads, 'only the feed keys were asked for');

        $this->database->reads = [];
        $this->store()->items(12, ['newest'], true);
        self::assertCount(2, $this->database->reads);
        self::assertStringContainsString("i.status <> 'gone'", $this->database->reads[1], 'items that left the feed are found by their status, however old');

        $this->database->reads = [];
        self::assertSame([], $this->store()->items(12));
        self::assertSame([], $this->database->reads, 'nothing to look up');

        $this->store()->items(12, array_map(static fn (int $i): string => 'k' . $i, range(1, 1200)));
        self::assertCount(3, $this->database->reads, 'long calendars are read in chunks');
    }

    /** Review finding: an approved candidate whose publish failed is reported as pending, so its item is not given a second candidate. */
    public function testAnApprovedButUnpublishedCandidateIsReportedAsPending(): void
    {
        $this->database->results['FROM wp_adct_pi_source_items i'] = [
            ['id' => '1', 'item_key' => 'k1', 'content_hash' => 'h', 'status' => 'active', 'candidate_id' => '7', 'last_start_at' => null, 'event_id' => null, 'open' => '0', 'pending' => '1', 'live_event' => null],
        ];

        self::assertTrue($this->store()->items(12, ['k1'])['k1']['pending']);
        self::assertStringContainsString("c.status = 'awaiting_approval' AND (c.approved_by IS NOT NULL OR c.decided_at IS NOT NULL)", $this->database->reads[0]);
        self::assertStringContainsString("c.status IN ('approved', 'failed')", $this->database->reads[0]);
    }

    public function testAHeldItemWritesNothing(): void
    {
        self::assertNull($this->store()->apply(self::source(), 'key1', self::event(), self::item(), FeedSync::HOLD, 'update', self::NOW));
        self::assertSame([], $this->database->writes);
    }

    public function testANewItemQueuesAnAwaitingApprovalCandidateWithItsItemAndAuditRow(): void
    {
        $id = $this->store()->apply(self::source(), 'key1', self::event(), null, FeedSync::CREATE, 'new', self::NOW);

        self::assertSame(101, $id);
        self::assertSame('START TRANSACTION', $this->database->writes[0]);
        $insert = $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates')[0];
        foreach (["'awaiting_approval'", "'ics'", ', 12,', "'ics-feed'", '\\"title\\":\\"Choir rehearsal\\"', 'match_kind', "'new'", 'From a calendar feed'] as $fragment) {
            self::assertStringContainsString($fragment, $insert);
        }
        self::assertStringNotContainsString('approved_by', $insert);
        self::assertStringNotContainsString('confirmed_by', $insert, 'nobody confirmed a feed item');
        $item = $this->database->writesLike('INSERT INTO wp_adct_pi_source_items')[0];
        self::assertStringContainsString("(12, 'key1', 'uid@example.test', '" . self::event()->contentHash() . "', 3, '2027-01-14 16:30:00', 'active', 101, NULL,", $item);
        self::assertSame('COMMIT', end($this->database->writes));
        self::assertSame([['source:12', AuditAction::FEED_ITEM_RECEIVED, 'event_candidate', 101, [
            'source_id' => 12, 'action' => FeedSync::CREATE, 'kind' => 'new', 'uid' => 'uid@example.test', 'approved_via' => null,
        ]]], $this->audit->writes);
    }

    public function testAnOpenCandidateIsRevisedInPlaceAndATrustedChangeCarriesTheAuthoritysApproval(): void
    {
        $item = self::item(eventId: 40, open: true);
        $id = $this->store()->apply(self::source(), 'key1', self::event(), $item, FeedSync::REVISE, 'update', self::NOW, true);

        self::assertSame(7, $id);
        $update = $this->database->writesLike('UPDATE wp_adct_pi_event_candidates c SET')[0];
        foreach (["match_kind = 'update'", 'match_event_id = 40', "approved_by = 'source:12'", "approved_via = 'contact_change'", "WHERE c.id = 7 AND c.status = 'awaiting_approval' AND c.decided_at IS NULL AND c.approved_by IS NULL"] as $fragment) {
            self::assertStringContainsString($fragment, $update);
        }
        self::assertSame([], $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates'));
        self::assertStringContainsString('event_id = 40', $this->database->writesLike('UPDATE wp_adct_pi_source_items')[0]);
        self::assertSame('contact_change', $this->audit->writes[0][4]['approved_via']);
    }

    public function testACandidateDecidedMeanwhileIsNotOverwrittenAndNewEventsAreNeverApproved(): void
    {
        $this->database->affected['UPDATE wp_adct_pi_event_candidates c SET updated_at'] = 0;
        $id = $this->store()->apply(self::source(), 'key1', self::event(), self::item(open: true), FeedSync::REVISE, 'new', self::NOW, true);

        self::assertSame(101, $id, 'a fresh candidate is queued instead');
        self::assertStringNotContainsString('approved_by', $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates')[0]);
    }

    public function testAVanishedPublishedEventAsksForCancellationFromItsLastFields(): void
    {
        $this->database->rows['SELECT fields, recurrence FROM wp_adct_pi_event_candidates WHERE id = 7'] = [
            'fields' => '{"title":"Choir rehearsal","event_date":"2027-01-14","status_flag":"scheduled"}', 'recurrence' => null,
        ];
        $this->store()->apply(self::source(), 'key1', null, self::item(eventId: 40), FeedSync::CREATE, 'cancellation', self::NOW);

        $insert = $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates')[0];
        foreach (['\\"status_flag\\":\\"cancelled\\"', "'cancellation'", ', 40,', 'removed from the source calendar'] as $fragment) {
            self::assertStringContainsString($fragment, $insert);
        }
        self::assertStringContainsString("SET status = 'gone'", $this->database->writesLike('UPDATE wp_adct_pi_source_items')[0]);
    }

    public function testAWithdrawnItemExpiresItsOpenCandidateAndAForgottenOneWritesNoAudit(): void
    {
        $this->store()->apply(self::source(), 'key1', self::event(cancelled: true), self::item(open: true), FeedSync::WITHDRAW, 'new', self::NOW);
        self::assertStringContainsString("c.status = 'expired', c.decided_by = 'system'", $this->database->writes[1]);
        self::assertStringContainsString("'removed_from_feed'", $this->database->writes[1]);
        self::assertSame(FeedSync::WITHDRAW, $this->audit->writes[0][4]['action']);

        $this->audit->writes = [];
        $this->store()->apply(self::source(), 'key2', self::event(cancelled: true), null, FeedSync::FORGET, 'new', self::NOW);
        self::assertSame([], $this->audit->writes);
        $items = $this->database->writesLike('INSERT INTO wp_adct_pi_source_items');
        self::assertStringContainsString("'cancelled', NULL, NULL", (string) end($items));
    }

    public function testANewPdfExpiresTheOpenCandidatesOfThePreviousOneAndQueuesTheParse(): void
    {
        $this->database->results['WHERE c.source_id = 12 AND'] = [['id' => '55']];
        $ids = $this->store()->replacePdfCandidates(self::source(SourceType::PDF_URL), [
            ['block_index' => 0, 'parish_id' => null, 'fields' => '{"title":"Youth Mass"}', 'recurrence' => null, 'confidence' => 0.4, 'parser_version' => 'p1', 'strategies' => '[]', 'notes' => '[]', 'ai_used' => 0, 'ai_provider' => null, 'ai_model' => null],
        ], 'abc', self::NOW);

        self::assertSame([101], $ids);
        self::assertStringContainsString("'superseded_by_new_pdf'", $this->database->writes[1]);
        self::assertStringContainsString('WHERE c.id = 55', $this->database->writes[1]);
        $insert = $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates')[0];
        foreach (['parish_id', "'pdf_url'", "'awaiting_approval'", '0.4', "'p1'"] as $fragment) {
            self::assertStringContainsString($fragment, $insert);
        }
        self::assertStringNotContainsString('block_index', $insert);
        self::assertSame('abc', $this->audit->writes[0][4]['document_sha256']);
    }

    public function testANewPdfDoesNotAskAgainAboutAnEventAlreadyDecided(): void
    {
        $this->database->results['d.source_id = 12'] = [['fields' => '{"title":"Youth  MASS","event_date":"2027-02-07","event_time":"10:00"}']];
        $row = ['block_index' => 0, 'parish_id' => null, 'recurrence' => null, 'confidence' => 0.9, 'parser_version' => 'p1', 'strategies' => '[]', 'notes' => '[]'];
        $ids = $this->store()->replacePdfCandidates(self::source(SourceType::PDF_URL), [
            ['fields' => '{"title":"Youth Mass","event_date":"2027-02-07","event_time":"10:00"}'] + $row,
            ['fields' => '{"title":"Youth Mass","event_date":"2027-02-14","event_time":"10:00"}'] + $row,
        ], 'abc', self::NOW);

        self::assertCount(1, $ids);
        self::assertStringContainsString('2027-02-14', $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates')[0]);
        self::assertStringContainsString("d.status IN ('published', 'rejected') OR d.approved_by IS NOT NULL", implode("\n", $this->database->reads));
    }

    public function testAFailedWriteRollsBack(): void
    {
        $database = new class extends \ADCT\ParishIntake\Infra\Database\DatabaseConnection {
            /** @var list<string> */
            public array $writes = [];

            public function __construct()
            {
            }

            public function prefix(): string
            {
                return 'wp_';
            }

            public function prepare(string $query, mixed ...$arguments): string
            {
                return $query;
            }

            public function query(string $query): int|false
            {
                $this->writes[] = $query;

                return str_starts_with($query, 'INSERT INTO wp_adct_pi_source_items') ? false : 1;
            }

            public function insertId(): int
            {
                return 9;
            }

            public function clearLastError(): void
            {
            }

            public function lastError(): string
            {
                return '';
            }
        };

        try {
            (new FeedStore($database, $this->audit))->apply(self::source(), 'k', self::event(), null, FeedSync::CREATE, 'new', self::NOW);
            self::fail('A failed write was ignored.');
        } catch (\RuntimeException) {
            self::assertSame('ROLLBACK', end($database->writes));
        }
    }

    /** ADR 0033: matching sees the parish's queued and live published events from every source. */
    public function testMatchRowsCoverEverySourceAndOnlyLivePublishedEvents(): void
    {
        $this->database->results["c.status IN ('draft', 'awaiting_approval'"] = [
            ['id' => '7', 'parish_id' => '4', 'fields' => '{"title":"Mass"}', 'recurrence' => null, 'status' => 'awaiting_approval', 'live_event' => null],
            ['id' => '8', 'parish_id' => '4', 'fields' => '{"title":"Fete"}', 'recurrence' => '{"rrule":"FREQ=WEEKLY"}', 'status' => 'published', 'live_event' => '40'],
            ['id' => '9', 'parish_id' => '4', 'fields' => 'not json', 'recurrence' => null, 'status' => 'draft', 'live_event' => null],
        ];

        $rows = $this->store()->matchRows(4);

        self::assertSame([
            ['id' => 7, 'parish_id' => 4, 'fields' => ['title' => 'Mass'], 'recurrence' => [], 'event_id' => null],
            ['id' => 8, 'parish_id' => 4, 'fields' => ['title' => 'Fete'], 'recurrence' => ['rrule' => 'FREQ=WEEKLY'], 'event_id' => 40],
        ], $rows);
        $sql = $this->database->reads[0];
        self::assertStringContainsString('WHERE c.parish_id = 4', $sql);
        self::assertStringNotContainsString('source_id', $sql, 'every source');
        self::assertStringContainsString("AND (c.status <> 'published' OR p.ID IS NOT NULL)", $sql);
    }

    public function testTheFoundOnQuestionGoesToTheMostRecentlyHeardFromVerifiedContact(): void
    {
        self::assertNull($this->store()->foundOnRecipient(4));
        $this->database->rows['FROM wp_adct_pi_parish_contacts'] = ['email' => 'office@example.test'];

        self::assertSame('office@example.test', $this->store()->foundOnRecipient(4));
        self::assertStringContainsString("WHERE parish_id = 4 AND trust = 'verified' AND receives_reminders = 1 ORDER BY last_seen_at DESC", $this->database->reads[1]);
    }

    private function store(): FeedStore
    {
        return new FeedStore($this->database, $this->audit);
    }

    private static function source(string $type = SourceType::ICS): Source
    {
        return new Source(12, 4, $type, $type === SourceType::ICS ? 'https://calendar.example.test/basic.ics' : 'https://parish.example.test/m.pdf');
    }

    private static function event(bool $cancelled = false): FeedEvent
    {
        return new FeedEvent('key1', 'uid@example.test', 3, $cancelled, ['title' => 'Choir rehearsal', 'event_date' => '2027-01-14'], [], '2027-01-14 16:30:00');
    }

    /** @return array{id: int, content_hash: string, status: string, event_id: int|null, open: bool, candidate_id: int|null, last_start_at: string|null} */
    private static function item(?int $eventId = null, bool $open = false): array
    {
        return ['id' => 3, 'content_hash' => 'old', 'status' => 'active', 'event_id' => $eventId, 'open' => $open, 'candidate_id' => 7, 'last_start_at' => null];
    }
}
