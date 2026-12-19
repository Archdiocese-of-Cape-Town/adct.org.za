<?php

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__, 3) . '/Support/WordPressStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/AdminWordPressStubs.php';
    require_once dirname(__DIR__, 3) . '/Support/WordPressCapabilityStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Intake\Admin {

    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Directory\ParishRepository;
    use ADCT\ParishIntake\Infra\Audit\ActorResolver;
    use ADCT\ParishIntake\Infra\Audit\AuditAction;
    use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use ADCT\ParishIntake\Intake\Admin\SourcesPage;
    use ADCT\ParishIntake\Intake\SourceRepository;
    use PHPUnit\Framework\TestCase;

    /** ADR 0031: only a settings manager may mark a feed trusted; every change of trust is audited. */
    final class SourceTrustTest extends TestCase
    {
        private const URL = 'https://calendar.example.test/basic.ics';

        protected function setUp(): void
        {
            $GLOBALS['adct_test_nonce_checks'] = [];
        }

        protected function tearDown(): void
        {
            $_POST = [];
            unset($GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_nonce_checks'], $GLOBALS['adct_test_redirect']);
        }

        public function testASettingsManagerCanTrustAFeedAndTheChangeIsAudited(): void
        {
            [$database, $audit] = $this->save([Capabilities::MANAGE_DIRECTORY, Capabilities::MANAGE_SETTINGS], ['trusted' => '1'], false);

            self::assertSame('1', $database->row['trusted']);
            self::assertSame(AuditAction::SOURCE_TRUST_CHANGED, $audit->writes[0]['action']);
            self::assertSame(['trusted' => true, 'type' => 'ics', 'parish_id' => null], $audit->writes[0]['details']);
            self::assertSame('adct_pi_source_save_0_9', $GLOBALS['adct_test_nonce_checks'][0]['action']);
        }

        public function testADirectoryManagerCannotGrantTrust(): void
        {
            [$database, $audit] = $this->save([Capabilities::MANAGE_DIRECTORY], ['trusted' => '1'], false);

            self::assertSame('0', $database->row['trusted']);
            self::assertSame([], $audit->writes);
        }

        public function testADirectoryManagerKeepsTrustOnTheSameFeedButLosesItOnANewAddress(): void
        {
            [$kept, $quiet] = $this->save([Capabilities::MANAGE_DIRECTORY], [], true);
            self::assertSame('1', $kept->row['trusted']);
            self::assertSame([], $quiet->writes);

            [$moved, $audit] = $this->save([Capabilities::MANAGE_DIRECTORY], ['identifier' => 'https://elsewhere.example.test/c.ics'], true);
            self::assertSame('0', $moved->row['trusted']);
            self::assertFalse($audit->writes[0]['details']['trusted']);
        }

        /** ADR 0031: a new or changed feed address must be https; an older http row keeps saving (e.g. to pause it). */
        public function testANewPlainHttpFeedAddressIsRefusedButAnUnchangedOneStillSaves(): void
        {
            try {
                $this->save([Capabilities::MANAGE_DIRECTORY], ['identifier' => 'http://elsewhere.example.test/c.ics'], false);
                self::fail('A plain-http feed address was saved.');
            } catch (\AdctTestWpDie $refused) {
                self::assertSame('Calendar, PDF and web feed (RSS) sources need an https:// address.', $refused->getMessage());
                self::assertSame(400, $refused->status);
            }

            [$database] = $this->save([Capabilities::MANAGE_DIRECTORY], ['status' => 'paused'], false, 'http://calendar.example.test/old.ics');
            self::assertSame('http://calendar.example.test/old.ics', $database->row['identifier']);
        }

        /**
         * @param list<string> $caps
         * @param array<string, string> $post
         * @return array{0: SourceTrustDatabase, 1: SourceTrustAudit}
         */
        private function save(array $caps, array $post, bool $trusted, string $stored = self::URL): array
        {
            $GLOBALS['adct_test_wp_caps'] = $caps;
            $_POST = array_replace(['source_id' => '9', 'parish_id' => '0', 'type' => 'ics', 'identifier' => $stored,
                'role' => 'monitored', 'status' => 'active', 'poll_interval_minutes' => '1440'], $post);
            $database = new SourceTrustDatabase(['id' => '9', 'parish_id' => null, 'type' => 'ics', 'identifier' => $stored,
                'role' => 'monitored', 'status' => 'active', 'trusted' => $trusted ? '1' : '0', 'consecutive_failures' => '0']);
            $audit = new SourceTrustAudit();
            $page = new SourcesPage(new SourceRepository($database), new ParishRepository($database), $audit,
                new ActorResolver(static fn (): string => 'settings@example.test'));
            try {
                $page->handleSaveSource();
                self::fail('The handler did not redirect.');
            } catch (\AdctTestRedirect) {
            }

            return [$database, $audit];
        }
    }

    /** One stored source; an UPDATE of `trusted` or `identifier` changes it. */
    final class SourceTrustDatabase extends DatabaseConnection
    {
        /** @param array<string, mixed> $row */
        public function __construct(public array $row)
        {
        }

        public function prefix(): string
        {
            return 'wp_';
        }

        public function prepare(string $query, mixed ...$arguments): string
        {
            return (string) preg_replace_callback('/%[sdf]/', static function (array $match) use (&$arguments): string {
                $value = array_shift($arguments);

                return $match[0] === '%s' ? "'" . addslashes((string) $value) . "'" : (string) $value;
            }, $query);
        }

        public function getRow(string $query): ?array
        {
            if (str_contains($query, 'AND id <> ')) {
                return null;
            }

            return str_contains($query, 'adct_pi_sources') ? $this->row : null;
        }

        public function getResults(string $query): array
        {
            return [];
        }

        public function query(string $query): int|false
        {
            if (str_starts_with($query, 'UPDATE') && preg_match("/`trusted` = (\\d)/", $query, $trusted) === 1) {
                $this->row['trusted'] = $trusted[1];
                preg_match("/`identifier` = '([^']*)'/", $query, $identifier);
                $this->row['identifier'] = $identifier[1] ?? $this->row['identifier'];
            }

            return 1;
        }

        public function insertId(): int
        {
            return 9;
        }

        public function escapeLike(string $text): string
        {
            return $text;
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

    final class SourceTrustAudit extends AuditLogRepository
    {
        /** @var list<array<string, mixed>> */
        public array $writes = [];

        public function __construct()
        {
        }

        public function write(string $actor, AuditAction $action, string $subjectType, int $subjectId, array $details): int
        {
            $this->writes[] = compact('actor', 'action', 'subjectType', 'subjectId', 'details');

            return count($this->writes);
        }
    }
}
