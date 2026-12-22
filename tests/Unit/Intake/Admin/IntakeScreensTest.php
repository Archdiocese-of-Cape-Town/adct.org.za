<?php

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__, 3) . '/Support/AdminWordPressStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/WordPressCapabilityStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/WordPressStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Intake\Admin {

    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Directory\ParishRepository;
    use ADCT\ParishIntake\Intake\Admin\InboundMessagesPage;
    use ADCT\ParishIntake\Intake\Admin\SourcesPage;
    use ADCT\ParishIntake\Intake\InboundMessageRepository;
    use ADCT\ParishIntake\Intake\SourceRepository;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;
    use ReflectionClass;
    use ReflectionProperty;

    /**
     * The Sources and Inbox screens render their lists from the repositories, with the form fields, nonce and
     * action names the handlers read.
     */
    final class IntakeScreensTest extends TestCase
    {
        protected function setUp(): void
        {
            $GLOBALS['adct_test_wp_caps'] = [Capabilities::MANAGE_DIRECTORY, Capabilities::REVIEW];
            $_GET = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_wp_caps']);
            $_GET = [];
        }

        public function testTheSourcesListShowsEachSourceWithItsScopeAndEditLink(): void
        {
            $database = new IntakeScreensDatabase([
                ['id' => 3, 'parish_id' => null, 'type' => 'email', 'identifier' => 'notices@example.test', 'role' => 'official', 'status' => 'active', 'poll_interval_minutes' => null, 'consecutive_failures' => 0],
                ['id' => 4, 'parish_id' => 9, 'parish_name' => 'St Invented', 'type' => 'email', 'identifier' => 'office@parish.example.test', 'role' => 'monitored', 'status' => 'paused', 'poll_interval_minutes' => null, 'consecutive_failures' => 0],
            ], 45);

            $html = $this->render(fn () => (new SourcesPage(new SourceRepository($database, new IntakeScreensClock()), new ParishRepository($database)))->renderPage());

            self::assertStringContainsString('<h1 class="wp-heading-inline">Sources</h1>', $html);
            self::assertStringContainsString('notices@example.test', $html);
            self::assertStringContainsString('Archdiocese-wide', $html);
            self::assertStringContainsString('St Invented', $html);
            self::assertStringContainsString('Edit in parish', $html);
            self::assertStringContainsString('45 sources', $html);
        }

        public function testTheAddSourceFormPostsTheSaveAction(): void
        {
            $_GET = ['action' => 'add'];
            $database = new IntakeScreensDatabase([], 0);

            $html = $this->render(fn () => (new SourcesPage(new SourceRepository($database, new IntakeScreensClock()), new ParishRepository($database)))->renderPage());

            self::assertStringContainsString('Add archdiocese-wide source', $html);
            self::assertStringContainsString('name="action" value="adct_pi_save_source"', $html);
            self::assertStringContainsString('name="source_nonce"', $html);
        }

        public function testTheInboxListsMessagesAndOffersReprocessingOnlyForFailedOnes(): void
        {
            $database = new IntakeScreensDatabase([
                ['id' => 7, 'sender_email' => 'office@parish.example.test', 'sender_name' => 'Parish Office', 'subject' => 'Bulletin', 'received_at' => '2026-12-01 08:00:00', 'status' => 'failed', 'error' => 'Could not read the message.', 'is_auto_reply' => 0],
                ['id' => 8, 'sender_email' => '', 'sender_name' => null, 'subject' => '', 'received_at' => '2026-12-01 09:00:00', 'status' => 'parsed', 'error' => null, 'is_auto_reply' => 1],
            ], 45);
            $page = (new ReflectionClass(InboundMessagesPage::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty($page, 'inboundMessages'))->setValue($page, new InboundMessageRepository($database));

            $html = $this->render(fn () => $page->renderPage());

            self::assertStringContainsString('<h1>Inbox</h1>', $html);
            self::assertStringContainsString('name="action" value="adct_pi_reprocess_inbound_messages"', $html);
            self::assertStringContainsString('name="adct_pi_reprocess_nonce"', $html);
            self::assertStringContainsString('name="reprocess_one" value="7"', $html);
            self::assertStringNotContainsString('name="reprocess_one" value="8"', $html);
            self::assertStringContainsString('Unknown sender', $html);
            self::assertStringContainsString('(No subject)', $html);
            self::assertStringContainsString('Automated or mailing-list message', $html);
            self::assertStringContainsString('45 messages', $html);
        }

        private function render(callable $render): string
        {
            ob_start();
            try {
                $render();
            } finally {
                $html = (string) ob_get_clean();
            }

            return $html;
        }
    }

    final class IntakeScreensClock implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-12-05T08:00:00+00:00');
        }
    }

    /** Answers every list query with the given rows and every count with the given total. */
    final class IntakeScreensDatabase extends DatabaseConnection
    {
        /** @param list<array<string, mixed>> $rows */
        public function __construct(private array $rows, private int $total)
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
            return 0;
        }

        public function getRow(string $query): ?array
        {
            return str_contains($query, 'COUNT(') ? ['total' => $this->total] : null;
        }

        public function getResults(string $query): array
        {
            return str_contains($query, 'adct_pi_parishes') && ! str_contains($query, 'sources') ? [] : $this->rows;
        }

        public function escapeLike(string $text): string
        {
            return $text;
        }

        public function insertId(): int
        {
            return 0;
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
}
