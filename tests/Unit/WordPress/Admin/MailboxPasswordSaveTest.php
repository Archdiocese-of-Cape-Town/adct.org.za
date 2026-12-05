<?php

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__, 3) . '/Support/WordPressCapabilityStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\WordPress\Admin {

    use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxEncryption;
    use ADCT\ParishIntake\Core\Ingestion\MailboxConnectionTestService;
    use ADCT\ParishIntake\Core\Ingestion\MailboxSettings;
    use ADCT\ParishIntake\Core\Ingestion\MailboxSettingsValidator;
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Core\Sources\SourceHealthRecorder;
    use ADCT\ParishIntake\Core\Sources\SourceRegistryService;
    use ADCT\ParishIntake\Infra\Settings\Secrets;
    use ADCT\ParishIntake\WordPress\Admin\MailboxesPage;
    use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
    use ADCT\ParishIntake\WordPress\Database\Repository\InboundMessageRepository;
    use ADCT\ParishIntake\WordPress\Database\Repository\MailboxRepository;
    use ADCT\ParishIntake\WordPress\Database\Repository\SourceRepository;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;
    use ReflectionMethod;
    use RuntimeException;

    /**
     * A saved password and the shared-constant approval must not follow a mailbox to another host or account.
     */
    final class MailboxPasswordSaveTest extends TestCase
    {
        private const PASSWORD_OPTION = 'adct_parish_intake_imap_password_mailbox_4';
        private const APPROVAL_OPTION = 'adct_parish_intake_imap_shared_approval_mailbox_4';

        /** @var array<string, string> */
        private array $options = [];

        protected function setUp(): void
        {
            $this->options = [self::PASSWORD_OPTION => 'old-server-password'];
            $GLOBALS['adct_test_wp_caps'] = ['adct_pi_manage_settings'];
            $_POST = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_wp_caps']);
            $_POST = [];
        }

        public function testChangingTheHostDropsTheSavedPassword(): void
        {
            $this->save($this->mailbox('imap.other.test'), $this->mailbox());

            self::assertArrayNotHasKey(self::PASSWORD_OPTION, $this->options);
        }

        public function testChangingTheUsernameDropsTheSavedPassword(): void
        {
            $this->save($this->mailbox(username: 'someone@example.test'), $this->mailbox());

            self::assertArrayNotHasKey(self::PASSWORD_OPTION, $this->options);
        }

        public function testAnUnchangedAccountKeepsItsPasswordAndANewOneReplacesIt(): void
        {
            $this->save($this->mailbox('IMAP.EXAMPLE.TEST.'), $this->mailbox());
            self::assertSame('old-server-password', $this->options[self::PASSWORD_OPTION]);

            $this->save($this->mailbox('imap.other.test'), $this->mailbox(), 'new-server-password');
            self::assertSame('new-server-password', $this->options[self::PASSWORD_OPTION]);
        }

        public function testOnlyAnAdministratorCanApproveTheSharedConstant(): void
        {
            $_POST['approve_shared_password'] = '1';
            $this->save($this->mailbox(), $this->mailbox());
            self::assertArrayNotHasKey(self::APPROVAL_OPTION, $this->options);
            self::assertSame('old-server-password', $this->secrets()->resolveMailboxPassword(
                'mailbox-4',
                $this->mailbox()->accountFingerprint()
            ));

            $GLOBALS['adct_test_wp_caps'][] = 'manage_options';
            $this->save($this->mailbox(), $this->mailbox());
            self::assertSame($this->mailbox()->accountFingerprint(), $this->options[self::APPROVAL_OPTION]);
            self::assertSame('shared-constant', $this->secrets()->resolveMailboxPassword(
                'mailbox-4',
                $this->mailbox()->accountFingerprint()
            ));
        }

        public function testAHostChangeWithdrawsTheApprovalAndTheSharedConstantIsNotSentThere(): void
        {
            $this->options[self::APPROVAL_OPTION] = $this->mailbox()->accountFingerprint();
            unset($this->options[self::PASSWORD_OPTION]);
            $moved = $this->mailbox('imap.attacker.test');

            $this->save($moved, $this->mailbox());

            self::assertArrayNotHasKey(self::APPROVAL_OPTION, $this->options);
            self::assertSame('', $this->secrets()->resolveMailboxPassword('mailbox-4', $moved->accountFingerprint()));
        }

        public function testAnAdministratorSaveWithoutTheBoxWithdrawsTheApproval(): void
        {
            $GLOBALS['adct_test_wp_caps'][] = 'manage_options';
            $this->options[self::APPROVAL_OPTION] = $this->mailbox()->accountFingerprint();

            $this->save($this->mailbox(), $this->mailbox());

            self::assertArrayNotHasKey(self::APPROVAL_OPTION, $this->options);
        }

        private function save(MailboxSettings $saved, ?MailboxSettings $current, string $password = ''): void
        {
            $page = $this->page();
            (new ReflectionMethod($page, 'saveSharedPasswordApproval'))->invoke($page, $saved, $current);
            (new ReflectionMethod($page, 'savePassword'))->invoke($page, $saved, $current, $password, false);
        }

        private function mailbox(string $host = 'imap.example.test', string $username = 'intake@example.test'): MailboxSettings
        {
            return new MailboxSettings(
                'Invented mailbox',
                $host,
                993,
                MailboxEncryption::SSL,
                $username,
                'INBOX',
                'Processed',
                30 * 1024 * 1024,
                true,
                4,
                23
            );
        }

        private function secrets(): Secrets
        {
            return new Secrets(
                static fn (string $name): ?string => $name === 'ADCT_PI_IMAP_PASSWORD' ? 'shared-constant' : null,
                fn (string $name): ?string => $this->options[$name] ?? null,
                function (string $name, string $value): bool {
                    $this->options[$name] = $value;

                    return true;
                },
                function (string $name): bool {
                    unset($this->options[$name]);

                    return true;
                }
            );
        }

        private function page(): MailboxesPage
        {
            $database = new MailboxPasswordSaveDatabase();
            $clock = new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-12-05T08:00:00+00:00');
                }
            };
            $sources = new SourceRepository($database);

            return new MailboxesPage(
                new MailboxRepository($database),
                new InboundMessageRepository($database),
                $sources,
                new SourceRegistryService($sources, $clock),
                new MailboxSettingsValidator(),
                new MailboxConnectionTestService(
                    new SourceHealthRecorder($sources, $clock),
                    static fn (): never => throw new RuntimeException('No connection in this test.')
                ),
                $this->secrets(),
                $clock
            );
        }
    }

    final class MailboxPasswordSaveDatabase implements DatabaseConnectionInterface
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
            return 0;
        }

        public function getRow(string $query): ?array
        {
            return null;
        }

        public function getResults(string $query): array
        {
            return [];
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
