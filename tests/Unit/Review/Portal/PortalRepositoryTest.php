<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Portal;

require_once __DIR__ . '/PortalTestDoubles.php';

use ADCT\ParishIntake\Directory\ParishActivity;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Review\Portal\PortalRepository;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0028: every portal read is bounded to the parish IDs the caller derived, and a submission is the
 * candidate plus its confirmation audit row in one transaction. Fixtures are synthetic.
 */
final class PortalRepositoryTest extends TestCase
{
    private PortalRecordingDatabase $database;
    private PortalRepository $portal;

    protected function setUp(): void
    {
        $this->database = new PortalRecordingDatabase();
        $clock = new PortalTestClock();
        $this->portal = new PortalRepository(
            $this->database,
            new EventCandidateStore(new EventCandidateRepository($this->database)),
            new AuditLogRepository($this->database, $clock),
            $clock,
            null,
            new AttachmentRepository($this->database)
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['adct_portal_posts'], $GLOBALS['adct_portal_meta'], $GLOBALS['adct_portal_terms']);
    }

    public function testParishesComeFromVerifiedContactRowsLinkedToThisAccount(): void
    {
        $this->database->results = [['id' => '4', 'name' => 'Fixture Parish']];

        self::assertSame([4 => 'Fixture Parish'], $this->portal->parishesFor(7, ' Office@Example.test '));
        $sql = $this->database->queries[0];
        self::assertStringContainsString("c.trust = 'verified'", $sql);
        self::assertStringContainsString("p.status = 'active'", $sql);
        // Review finding: scope is the account (wp_user_id), never a bare address match, so an account whose email
        // was changed to a not-yet-linked contact's address gets nothing. A row added later for an address that
        // already has a row linked to this very account (a second parish) counts too.
        self::assertStringContainsString("c.email = 'office@example.test' AND (c.wp_user_id = 7 OR (c.wp_user_id IS NULL", $sql);
        self::assertStringContainsString('linked.email = c.email AND linked.wp_user_id = 7', $sql);
        self::assertSame([], $this->portal->parishesFor(0, 'office@example.test'), 'No account, no parishes.');
        self::assertCount(1, $this->database->queries);
    }

    public function testEventsAndPendingAreBoundToTheGivenParishes(): void
    {
        self::assertSame([], $this->portal->events([]));
        self::assertSame([], $this->portal->pending([]));
        self::assertSame([], $this->database->queries, 'No parishes, no query.');

        $this->portal->events([4, 9]);
        $this->portal->pending([4, 9]);
        [$events, $pending] = $this->database->queries;
        self::assertStringContainsString("parish.meta_value IN ('4', '9')", $events);
        self::assertStringContainsString("p.post_type = 'adct_event' AND p.post_status = 'publish'", $events);
        self::assertStringContainsString("last_start >= '2026-09-01 08:00:00'", $events, 'Recent means the last 30 days.');
        self::assertStringContainsString('parish_id IN (4, 9)', $pending);
        self::assertStringContainsString('decided_at IS NULL', $pending);
    }

    public function testAnEventOutsideTheCallersParishesIsNotReturned(): void
    {
        $post = new \WP_Post(5);
        $post->post_title = 'Fixture retreat';
        $post->post_content = 'Bring lunch.';
        $GLOBALS['adct_portal_posts'] = [5 => $post];
        $GLOBALS['adct_portal_meta'] = [5 => [
            'parish_id' => '4', 'venue_id' => '12', 'start_local' => '2026-10-12T09:00', 'end_local' => '2026-10-12T15:00',
            'rrule' => 'FREQ=WEEKLY;BYDAY=MO', 'featured' => '1', 'status_flag' => 'scheduled',
        ]];
        $GLOBALS['adct_portal_terms'] = [5 => ['retreat']];

        self::assertNull($this->portal->event(5, [9]));
        self::assertNull($this->portal->event(6, [4]), 'An unknown post is not an event.');

        $event = $this->portal->event(5, [4]);
        self::assertNotNull($event);
        self::assertSame(4, $event['parish_id']);
        self::assertSame('2026-10-12', $event['fields']['event_date']);
        self::assertSame('09:00', $event['fields']['event_time']);
        self::assertSame(12, $event['fields']['venue_id']);
        self::assertSame('retreat', $event['fields']['event_type']);
        self::assertTrue($event['fields']['featured']);
        self::assertSame(['rrule' => 'FREQ=WEEKLY;BYDAY=MO'], $event['recurrence']);

        $post->post_status = 'draft';
        self::assertNull($this->portal->event(5, [4]), 'Only a published event can be changed here.');
    }

    public function testASubmissionIsTheCandidateAndItsConfirmationInOneTransaction(): void
    {
        $id = $this->portal->submit(4, ['title' => 'Fixture retreat', 'event_date' => '2026-10-12'], [], 'new', null, 'office@example.test', false, ['changed_fields' => []]);

        self::assertSame(42, $id);
        $queries = $this->database->queries;
        self::assertSame('START TRANSACTION', $queries[0]);
        self::assertSame('COMMIT', end($queries));
        $insert = $this->matching('adct_pi_event_candidates');
        self::assertStringContainsString("'portal'", $insert);
        self::assertStringContainsString("'awaiting_approval'", $insert);
        self::assertStringContainsString("'office@example.test'", $insert, 'The contact confirmed it.');
        self::assertStringNotContainsString('approved_via', $insert);
        $audit = $this->matching('adct_pi_audit_log');
        self::assertStringContainsString("'submitter_confirmed'", $audit);
        self::assertStringContainsString('"source":"portal"', $audit);
    }

    /** ADR 0037: the poster's row names the candidate and is part of the same transaction. */
    public function testAPosterIsSavedWithItsCandidateOrNotAtAll(): void
    {
        $poster = ['filename' => 'fete.png', 'mime_type' => 'image/png', 'size_bytes' => 3, 'storage_path' => 'stored.png', 'status' => 'pending'];
        $fields = ['title' => 'Fixture retreat', 'event_date' => '2026-10-12'];
        $this->portal->submit(4, $fields, [], 'new', null, 'office@example.test', false, [], $poster);

        $insert = $this->matching('INSERT INTO wp_adct_pi_attachments');
        self::assertStringContainsString('candidate_id', $insert);
        self::assertStringContainsString("0, 42, ", $insert, 'No message; the candidate just saved.');
        self::assertStringContainsString('"poster":true', $this->matching('adct_pi_audit_log'));
        self::assertSame('COMMIT', end($this->database->queries));

        $this->database->queries = [];
        $this->database->failOn = 'INSERT INTO wp_adct_pi_attachments';
        try {
            $this->portal->submit(4, $fields, [], 'new', null, 'office@example.test', false, [], $poster);
            self::fail('A poster that cannot be recorded must fail the submission.');
        } catch (\RuntimeException) {
        }
        self::assertSame('ROLLBACK', end($this->database->queries));
    }

    public function testASubmissionMarksTheParishHeardFromAfterCommittingAndAFailureThereKeepsIt(): void
    {
        foreach ([false, true] as $fails) {
            $database = new PortalRecordingDatabase();
            $clock = new PortalTestClock();
            $activity = new class ($fails) extends ParishActivity {
                /** @var list<array{int, string}> */
                public array $heard = [];

                public function __construct(private readonly bool $fails)
                {
                }

                public function heardFromPortal(int $parishId, string $email, \DateTimeImmutable $at): void
                {
                    $this->heard[] = [$parishId, $email];
                    if ($this->fails) {
                        throw new \RuntimeException('down');
                    }
                }
            };
            $portal = new PortalRepository($database, new EventCandidateStore(new EventCandidateRepository($database)), new AuditLogRepository($database, $clock), $clock, $activity);

            self::assertSame(42, $portal->submit(4, ['title' => 'Fixture retreat', 'event_date' => '2026-10-12'], [], 'new', null, 'office@example.test'));
            self::assertSame([[4, 'office@example.test']], $activity->heard);
            self::assertSame('COMMIT', end($database->queries));
        }
    }

    public function testASecondChangeToTheSameEventIsRefusedAndRolledBack(): void
    {
        $this->database->rows = ['FOR UPDATE' => ['ID' => 5], "match_event_id = 5 AND status = 'awaiting_approval'" => ['id' => 30]];

        try {
            $this->portal->submit(4, ['title' => 'Changed'], [], 'update', 5, 'office@example.test');
            self::fail('A second pending change must be refused.');
        } catch (DomainException $refusal) {
            self::assertSame('A change to this event is already waiting for approval.', $refusal->getMessage());
        }
        self::assertSame('ROLLBACK', end($this->database->queries));
        self::assertSame('', $this->matching('INSERT INTO'));
    }

    public function testAnAllowedContactChangeIsRecordedAsApprovedByTheContact(): void
    {
        $this->database->rows = ['FOR UPDATE' => ['ID' => 5]];

        $this->portal->submit(4, ['title' => 'Changed'], [], 'update', 5, 'office@example.test', true);

        $insert = $this->matching('adct_pi_event_candidates');
        self::assertStringContainsString("'contact_change'", $insert);
        self::assertStringContainsString('match_event_id', $insert);
        self::assertStringContainsString('"approved_via":"contact_change"', $this->matching('adct_pi_audit_log'));
    }

    public function testTheStoreTakesOnlyAParishAndAnEventForAChange(): void
    {
        $store = new EventCandidateStore(new EventCandidateRepository($this->database));
        foreach ([[0, 'new', null], [4, 'new', 5], [4, 'update', null], [4, 'postponement', 5]] as [$parish, $kind, $event]) {
            try {
                $store->addSubmission($parish, ['title' => 'x'], [], $kind, $event, 'office@example.test', '2026-10-01 08:00:00');
                self::fail('Refused: ' . $kind);
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $this->database->queries);
    }

    private function matching(string $needle): string
    {
        foreach ($this->database->queries as $query) {
            if (str_starts_with($query, 'INSERT') && str_contains($query, $needle)) {
                return $query;
            }
        }

        return '';
    }
}
