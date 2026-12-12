<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

require_once __DIR__ . '/../../Support/WordPressStubs.php';
require_once __DIR__ . '/../../Support/AdminWordPressStubs.php';
require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';

use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Approval\ApprovalRouteSnapshot;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Directory\ParishCsvImporter;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ports\ApprovalRouteRepositoryInterface;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\ContactService;
use ADCT\ParishIntake\Directory\DeaneryRepository;
use ADCT\ParishIntake\Directory\DirectoryImport;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Directory\ParishesPage;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Directory\VenueRepository;
use ADCT\ParishIntake\Directory\Venues;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditEntry;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditQuery;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Intake\Admin\SourcesPage;
use ADCT\ParishIntake\Ops\SubjectAuditPanel;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Intake\SourceRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class ParishesPageTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedGet;

    /** @var array<string, mixed> */
    private array $savedPost;

    protected function setUp(): void
    {
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $GLOBALS['adct_test_wp_caps'] = [Capabilities::MANAGE_DIRECTORY];
        $GLOBALS['adct_test_nonce_checks'] = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        unset($GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_nonce_checks'], $GLOBALS['adct_test_redirect']);
    }

    /** Without an Activity tab the trail exists but is reachable only by guessing a query string (#58). */
    public function testTheParishScreenOffersActivityAmongItsTabs(): void
    {
        $markup = $this->render('details');

        self::assertStringContainsString('>Activity</a>', $markup);
        self::assertStringContainsString('tab=activity', $markup);
        self::assertStringContainsString('<strong>Reviewers only.</strong>', $markup);
        self::assertStringContainsString('<h2>Contacts</h2>', $markup);
    }

    /** The tab reads every contact of this parish, so the panel shows this parish's activity and nobody else's. */
    public function testTheParishActivityTabReadsEveryContactOfThatParish(): void
    {
        $reader = new PageAuditReader([
            new AuditEntry(1, 'dean@example.test', 'contact_verified', AuditSubjectType::PARISH_CONTACT, 7, '{"email":"office@parish.example.test"}', new DateTimeImmutable('2026-10-09T15:04:05+00:00')),
            new AuditEntry(2, 'dean@example.test', 'contact_blocked', AuditSubjectType::PARISH_CONTACT, 8, '{"email":"fr@parish.example.test"}', new DateTimeImmutable('2026-10-10T09:00:00+00:00')),
        ]);

        $markup = $this->render('activity', $reader);

        self::assertStringContainsString('Activity for St Mary', $markup);
        self::assertStringContainsString('Contact verified', $markup);
        self::assertStringContainsString('Contact blocked', $markup);
        self::assertSame(AuditSubjectType::PARISH_CONTACT, $reader->queries[0]->subjectType);
        self::assertSame([7, 8], [$reader->queries[0]->subjectId, $reader->queries[1]->subjectId]);
    }

    public function testTheActivityTabSaysSoWhenTheTrailCannotBeRead(): void
    {
        self::assertStringContainsString('<p>The audit trail could not be read.</p>', $this->render('activity'));
    }

    /**
     * The fix: a contact added on the parish screen was audited with subject 0, so it never showed on the
     * parish's own Activity tab. It is now audited against the row the link created.
     */
    public function testAContactAddedOnTheParishScreenIsAuditedAgainstItsNewRow(): void
    {
        $contacts = new PageContactStore();
        $writer = new PageAuditWriter();
        $_POST = ['parish_id' => '3', 'contact_id' => '0', 'contact_action' => 'save', 'email' => 'new@parish.example.test', 'receives_reminders' => '1'];

        try {
            $this->page(null, $contacts, $writer)->handleContactAction();
            self::fail('The handler did not redirect.');
        } catch (\AdctTestRedirect) {
        }

        self::assertSame('adct_pi_parish_contact_save_3_0', $GLOBALS['adct_test_nonce_checks'][0]['action']);
        self::assertSame(AuditAction::CONTACT_LINKED, $writer->writes[0]['action']);
        self::assertSame(1, $writer->writes[0]['subjectId']);
        self::assertSame(['email' => 'new@parish.example.test', 'parish_id' => 3, 'trust' => SenderTrust::UNKNOWN], $writer->writes[0]['details']);
        self::assertStringContainsString('contact_saved=1', (string) $GLOBALS['adct_test_redirect']);
    }

    /** Every exported cell passes the spreadsheet formula guard; a phone number keeps its leading plus. */
    public function testExportRowsFollowTheTemplateHeadersAndAreFormulaGuarded(): void
    {
        $row = ParishesPage::exportRow([
            'slug' => 'st-mary', 'name' => '=HYPERLINK("http://evil.test")', 'kind' => 'outstation', 'parent_slug' => 'st-john',
            'phone' => '+27 21 000 0000', 'notes' => '@SUM(A1)', 'reminders_enabled' => 0, 'status' => null,
        ]);
        $values = array_combine(ParishCsvImporter::HEADERS, $row);

        self::assertSame("'=HYPERLINK(\"http://evil.test\")", $values['name']);
        self::assertSame("'@SUM(A1)", $values['notes']);
        self::assertSame('+27 21 000 0000', $values['phone']);
        self::assertSame('no', $values['is_mother_parish']);
        self::assertSame('st-john', $values['parent_slug']);
        self::assertSame('no', $values['reminders_enabled']);
        self::assertSame('active', $values['status']);
        self::assertSame('', ParishesPage::exportRow(['slug' => 'st-john'])[array_search('is_mother_parish', ParishCsvImporter::HEADERS, true)]);
    }

    public function testTheMapHelperPrefersCoordinatesThenTheAddress(): void
    {
        self::assertSame('Find on OpenStreetMap', ParishesPage::mapLink(['latitude' => '-33.9', 'longitude' => '18.4'])['label']);
        self::assertSame('Find address on Google Maps', ParishesPage::mapLink(['latitude' => '91', 'longitude' => '18.4', 'address' => '1 Main Rd'])['label']);
        self::assertSame(['url' => 'https://www.google.com/maps/', 'label' => 'Find on Google Maps'], ParishesPage::mapLink([]));
    }

    private function render(string $tab, ?AuditLogRepository $reader = null): string
    {
        $_GET = ['action' => 'edit', 'id' => '3', 'tab' => $tab];
        ob_start();
        try {
            $this->page($reader)->renderPage();
        } finally {
            $markup = (string) ob_get_clean();
        }

        return $markup;
    }

    private function page(?AuditLogRepository $reader = null, ?ParishContactRepository $contacts = null, ?AuditLogRepository $writer = null): ParishesPage
    {
        $database = new PageDirectoryDatabase();
        $clock = new PageClock();
        $parishes = new ParishRepository($database);
        $deaneries = new DeaneryRepository($database);
        $contacts ??= new ParishContactRepository($database);
        $venues = new VenueRepository($database);
        $contactService = new ContactService($contacts, $clock, $writer, new ActorResolver(static fn (): string => 'dean@example.test'));
        $sources = new SourceRepository($database, $clock);

        return new ParishesPage(
            $parishes,
            $deaneries,
            $contacts,
            $contactService,
            new DirectoryImport($parishes, $deaneries, $contactService, $sources, new Venues($venues, $clock), $clock),
            new ApprovalRouteResolver(new PageRouteRepository()),
            $venues,
            new Venues($venues, $clock),
            $clock,
            new SourcesPage($sources, $parishes),
            $reader === null ? null : new SubjectAuditPanel($reader, $clock, new DateTimeZone('Africa/Johannesburg'))
        );
    }
}

final class PageClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-12T09:30:00+02:00');
    }
}

final class PageAuditReader extends AuditLogRepository
{
    /** @var list<AuditQuery> */
    public array $queries = [];

    /** @param list<AuditEntry> $entries */
    public function __construct(private array $entries = [])
    {
    }

    public function entries(AuditQuery $query): array
    {
        $this->queries[] = $query;

        return $this->entries;
    }

    public function count(AuditQuery $query): int
    {
        $this->queries[] = $query;

        return count($this->entries);
    }
}

final class PageAuditWriter extends AuditLogRepository
{
    public function __construct()
    {
    }

    /** @var list<array<string, mixed>> */
    public array $writes = [];

    public function write(string $actor, AuditAction $action, string $subjectType, int $subjectId, array $details): int
    {
        $this->writes[] = compact('actor', 'action', 'subjectType', 'subjectId', 'details');

        return count($this->writes);
    }
}

/** A parish with no active deanery approver, so the route is reviewers only. */
final class PageRouteRepository implements ApprovalRouteRepositoryInterface
{
    public function findForParish(int $parishId): ?ApprovalRouteSnapshot
    {
        return new ApprovalRouteSnapshot(1, true, []);
    }
}

/** The links a contact save reads and writes, in memory. */
final class PageContactStore extends ParishContactRepository
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    public function __construct()
    {
    }

    public function findByEmail(string $email): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => $row['email'] === $email));
    }

    public function findForParish(int $parishId): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => $row['parish_id'] === $parishId));
    }

    public function saveLink(int $parishId, string $email, string $displayName, string $roleLabel, bool $receivesReminders, string $trust, ?string $verifiedAt, string $timestamp): void
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = ['id' => $id, 'parish_id' => $parishId, 'email' => $email, 'trust' => $trust, 'verified_at' => $verifiedAt];
    }

    public function setTrustForEmail(string $email, string $trust, ?string $verifiedAt, string $timestamp): int
    {
        foreach ($this->rows as $id => $row) {
            if ($row['email'] === $email) {
                $this->rows[$id]['trust'] = $trust;
            }
        }

        return 1;
    }
}

/** One parish row and its two contacts; every other read is empty. */
final class PageDirectoryDatabase extends DatabaseConnection
{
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
        return 1;
    }

    public function getRow(string $query): ?array
    {
        return $this->getResults($query)[0] ?? null;
    }

    public function getResults(string $query): array
    {
        // findAllForImport() selects the office email; findWithRelations() joins the deanery.
        if (str_contains($query, 'office_email') || str_contains($query, 'LEFT JOIN')) {
            return [[
                'id' => 3, 'name' => 'St Mary', 'slug' => 'st-mary', 'kind' => 'parish', 'deanery_id' => 1, 'parent_parish_id' => null,
                'deanery_name' => 'Cape Town Central', 'deanery_slug' => 'cape-town-central', 'parent_name' => null, 'parent_slug' => null,
                'phone' => '', 'address' => '', 'latitude' => null, 'longitude' => null, 'status' => 'active',
            ]];
        }
        if (str_contains($query, 'adct_pi_parish_contacts')) {
            return [
                ['id' => 7, 'parish_id' => 3, 'email' => 'office@parish.example.test'],
                ['id' => 8, 'parish_id' => 3, 'email' => 'fr@parish.example.test'],
            ];
        }

        return [];
    }

    public function escapeLike(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function insertId(): int
    {
        return 1;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return '';
    }
}
