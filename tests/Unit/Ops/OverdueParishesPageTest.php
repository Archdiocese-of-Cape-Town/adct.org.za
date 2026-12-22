<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Ops;

require_once __DIR__ . '/../../Support/WordPressStubs.php';
require_once __DIR__ . '/../../Support/AdminWordPressStubs.php';
require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';
require_once __DIR__ . '/../../Support/OpsWordPressStubs.php';

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Directory\FollowUpRepository;
use ADCT\ParishIntake\Directory\ParishReminderSettings;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Ops\OverdueParishesPage;
use ADCT\ParishIntake\Tests\Unit\Confirm\ConfirmDoubles;
use ADCT\ParishIntake\Tests\Unit\Confirm\RecordingAudit;
use PHPUnit\Framework\TestCase;

/** ADR 0030: the overdue report, its CSV export and the manual follow-up form. */
final class OverdueParishesPageTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedGet;

    /** @var array<string, mixed> */
    private array $savedPost;

    private OverdueFollowUps $followUps;
    private RecordingAudit $audit;

    protected function setUp(): void
    {
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $GLOBALS['adct_test_wp_caps'] = [Capabilities::MANAGE_DIRECTORY];
        $GLOBALS['adct_test_nonce_checks'] = [];
        $this->followUps = new OverdueFollowUps();
        $this->audit = new RecordingAudit();
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        unset($GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_nonce_checks'], $GLOBALS['adct_test_redirect']);
    }

    public function testTheReportListsOnlyOverdueParishesMostOverdueFirstWithTheirFollowUps(): void
    {
        $this->followUps->summary = [4 => ['last_reminder_at' => '2026-09-01 06:00:00', 'latest' => [
            'parish_id' => '4', 'kind' => 'manual', 'channel' => 'phone', 'sent_at' => '2026-09-05 06:00:00', 'outcome' => 'no_answer', 'note' => null,
        ]]];
        $_GET = [];

        ob_start();
        $this->page()->renderPage();
        $markup = (string) ob_get_clean();

        self::assertStringContainsString('Reminder emails to overdue parishes are switched off', $markup);
        self::assertLessThan(strpos($markup, 'St Mary &amp; Joseph'), strpos($markup, 'Never Heard'));
        self::assertStringNotContainsString('Recent Parish', $markup);
        self::assertStringNotContainsString('Unmonitored', $markup);
        self::assertStringContainsString('2026-09-05 08:00 Follow-up (Phone call)', $markup);
        self::assertStringContainsString('<td>No answer</td>', $markup);
        self::assertStringContainsString('orderby=name&amp;order=asc', $markup);
        self::assertStringContainsString('action=adct_pi_overdue_export', $markup);
    }

    public function testTheExportFollowsTheChosenOrderAndGuardsEveryCellAgainstFormulas(): void
    {
        $lines = $this->page()->exportLines('name', false);

        self::assertSame(['Parish', 'Deanery', 'Cadence (days)', 'Last heard from', 'Days overdue', 'Reminders', 'Last reminder', 'Latest follow-up', 'Outcome'], $lines[0]);
        self::assertSame("'=Never Heard", $lines[1][0]);
        self::assertSame(['Never', '286', 'Nobody opted in'], array_slice($lines[1], 3, 3));
        self::assertSame(['St Mary & Joseph', 'Southern', '30', '2026-08-01 10:00', '41', 'Off (site-wide)'], array_slice($lines[2], 0, 6));
        self::assertCount(3, $lines);
    }

    public function testAManualFollowUpIsRecordedAuditedAndSendsYouBackToTheParish(): void
    {
        $_POST = ['parish_id' => '4', 'channel' => 'phone', 'outcome' => 'events_promised', 'note' => ' Spoke to Fr John '];

        try {
            $this->page()->handleRecordFollowUp();
            self::fail('The handler did not redirect.');
        } catch (\AdctTestRedirect) {
        }

        self::assertSame('adct_pi_parish_follow_up_4', $GLOBALS['adct_test_nonce_checks'][0]['action']);
        self::assertSame([[4, 'manual', 'phone', 'Spoke to Fr John', 'events_promised']], $this->followUps->recorded);
        self::assertSame([['director@example.test', AuditAction::FOLLOW_UP_RECORDED, 'parish', 4, ['channel' => 'phone', 'outcome' => 'events_promised']]], $this->audit->writes);
        self::assertStringContainsString('tab=follow_ups', (string) $GLOBALS['adct_test_redirect']);
        self::assertStringContainsString('follow_up_saved=1', (string) $GLOBALS['adct_test_redirect']);
    }

    public function testAnUnknownParishOrAnUnlistedOutcomeIsRefusedAndNothingIsWritten(): void
    {
        foreach ([[['parish_id' => '99', 'channel' => 'phone', 'outcome' => 'reached'], 404], [['parish_id' => '4', 'channel' => 'sms', 'outcome' => 'reached'], 400], [['parish_id' => '4', 'channel' => 'visit', 'outcome' => 'made_up'], 400]] as [$post, $status]) {
            $_POST = $post;
            try {
                $this->page()->handleRecordFollowUp();
                self::fail('Accepted ' . json_encode($post));
            } catch (\AdctTestWpDie $refused) {
                self::assertSame($status, $refused->status);
            }
        }
        self::assertSame([], $this->followUps->recorded);
        self::assertSame([], $this->audit->writes);
    }

    public function testWithoutTheCapabilityNothingIsShownOrRecorded(): void
    {
        $GLOBALS['adct_test_wp_caps'] = [Capabilities::REVIEW];
        $_POST = ['parish_id' => '4', 'channel' => 'phone', 'outcome' => 'reached'];

        try {
            $this->page()->handleRecordFollowUp();
            self::fail('A reviewer recorded a follow-up.');
        } catch (\AdctTestWpDie $refused) {
            self::assertSame(403, $refused->status);
        }
        self::assertSame([], $GLOBALS['adct_test_nonce_checks']);
        self::assertSame([], $this->followUps->recorded);
    }

    public function testTheParishTabShowsWhereTheParishStandsItsLogAndTheForm(): void
    {
        $this->followUps->log = [['id' => '2', 'kind' => 'inactivity_reminder', 'channel' => 'email', 'sent_at' => '2026-09-01 06:00:00', 'outcome' => 'queued', 'note' => '<b>1 contact(s)</b>']];

        ob_start();
        $this->page()->renderParishTab(4);
        $markup = (string) ob_get_clean();

        self::assertStringContainsString('<strong>Last heard from:</strong> 2026-08-01 10:00. Expected every 30 days. Overdue by 41 day(s).', $markup);
        self::assertStringContainsString('<td>Reminder email</td>', $markup);
        self::assertStringContainsString('&lt;b&gt;1 contact(s)&lt;/b&gt;', $markup);
        self::assertStringContainsString('name="action" value="adct_pi_parish_follow_up"', $markup);
        self::assertStringContainsString('value="events_promised"', $markup);
    }

    private function page(): OverdueParishesPage
    {
        return new OverdueParishesPage(
            new OverdueParishes(),
            $this->followUps,
            $this->audit,
            new ActorResolver(static fn (): string => 'director@example.test'),
            ConfirmDoubles::clock('2026-10-12 09:15:00'),
            static fn (): ParishReminderSettings => new ParishReminderSettings(false)
        );
    }
}

final class OverdueParishes extends ParishRepository
{
    private const ROWS = [
        ['id' => '4', 'name' => 'St Mary & Joseph', 'deanery_name' => 'Southern', 'expected_cadence_days' => null, 'reminders_enabled' => '1',
            'reminder_contacts' => '2', 'last_received_at' => '2026-08-01 08:00:00', 'created_at' => '2025-01-01 00:00:00', 'status' => 'active'],
        ['id' => '5', 'name' => 'Recent Parish', 'deanery_name' => null, 'expected_cadence_days' => '30', 'reminders_enabled' => '1',
            'reminder_contacts' => '1', 'last_received_at' => '2026-10-01 08:00:00', 'created_at' => '2025-01-01 00:00:00', 'status' => 'active'],
        ['id' => '6', 'name' => 'Unmonitored', 'deanery_name' => null, 'expected_cadence_days' => '0', 'reminders_enabled' => '1',
            'reminder_contacts' => '1', 'last_received_at' => null, 'created_at' => '2025-01-01 00:00:00', 'status' => 'active'],
        ['id' => '7', 'name' => '=Never Heard', 'deanery_name' => null, 'expected_cadence_days' => null, 'reminders_enabled' => '1',
            'reminder_contacts' => '0', 'last_received_at' => null, 'created_at' => '2025-11-30 00:00:00', 'status' => 'active'],
    ];

    public function __construct()
    {
    }

    public function findForMonitoring(): array
    {
        return self::ROWS;
    }

    public function findById(int $id): ?array
    {
        foreach (self::ROWS as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }
}

final class OverdueFollowUps extends FollowUpRepository
{
    /** @var list<list<mixed>> */
    public array $recorded = [];

    /** @var array<int, array{last_reminder_at: ?string, latest: ?array<string, mixed>}> */
    public array $summary = [];

    /** @var list<array<string, mixed>> */
    public array $log = [];

    public function __construct()
    {
    }

    public function record(?int $parishId, string $kind, string $channel, ?string $note = null, ?string $sentAt = null, ?string $outcome = null): bool
    {
        $this->recorded[] = [$parishId, $kind, $channel, $note, $outcome];

        return true;
    }

    public function forParish(int $parishId, int $limit = 50): array
    {
        return $this->log;
    }

    public function summaryByParish(): array
    {
        return $this->summary;
    }
}
