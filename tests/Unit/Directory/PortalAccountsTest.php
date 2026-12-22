<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Directory\PortalAccounts;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0029: the parish screen's "Invite to My events" and "Log out everywhere". Each test runs in its own process,
 * because the WordPress user functions declared here would otherwise leak into every other suite.
 */
#[RunTestsInSeparateProcesses]
final class PortalAccountsTest extends TestCase
{
    private const OFFICE = 'office@parish.example.test';

    /** @var list<OutboundEmail> */
    private array $mail = [];
    /** @var list<ActionTokenRecord> */
    private array $issued = [];
    /** @var list<array{0: list<ActionTokenPurpose>, 1: string, 2: list<int>}> */
    private array $revoked = [];
    /** @var list<array{0: string, 1: int}> */
    private array $linked = [];
    private MailQueueStatus $mailStatus = MailQueueStatus::QUEUED;

    protected function setUp(): void
    {
        eval(<<<'PHP'
            namespace {
                class WP_User
                {
                    public array $roles = [];
                    public array $caps = [];
                    public int $user_status = 0;
                    public function __construct(public int $ID = 0, public string $user_email = '') {}
                    public function add_role(string $role): void { $this->roles[] = $role; $this->caps[$role] = true; }
                }
                class WP_Session_Tokens
                {
                    public function __construct(private int $userId) {}
                    public static function get_instance(int $userId): self { return new self($userId); }
                    public function destroy_all(): void { $GLOBALS['pa_destroyed'][] = $this->userId; }
                }
                function add_query_arg(string $key, string $value, string $url): string { return $url . (str_contains($url, '?') ? '&' : '?') . $key . '=' . $value; }
                function home_url(string $path = ''): string { return 'https://example.test' . $path; }
            }
            namespace ADCT\ParishIntake\Directory {
                function get_user_by(string $field, mixed $value): ?\WP_User
                {
                    foreach ($GLOBALS['pa_users'] as $user) {
                        if (($field === 'email' && $user->user_email === strtolower(trim((string) $value))) || ($field === 'id' && $user->ID === $value)) {
                            return $user;
                        }
                    }
                    return null;
                }
                function get_role(string $role): ?object { return $role === 'parish_contact' ? new \stdClass() : null; }
                function sanitize_user(string $name, bool $strict = false): string { return (string) preg_replace('/[^a-z0-9._-]/', '', strtolower($name)); }
                function username_exists(string $login): bool { return in_array($login, $GLOBALS['pa_logins'], true); }
                function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat('p', $length); }
                function is_wp_error(mixed $value): bool { return false; }
                function wp_insert_user(array $data): int
                {
                    $GLOBALS['pa_inserted'][] = $data;
                    $user = new \WP_User(90, $data['user_email']);
                    $user->roles = [$data['role']];
                    $user->caps = [$data['role'] => true];
                    $GLOBALS['pa_users'][] = $user;
                    return 90;
                }
            }
            namespace ADCT\ParishIntake\Review\Login {
                function get_user_by(string $field, mixed $value): ?\WP_User { return \ADCT\ParishIntake\Directory\get_user_by($field, $value); }
                function user_can(\WP_User $user, string $capability): bool { return isset($user->caps[$capability]) || ($capability === 'adct_pi_approve_deanery' && in_array('deanery_approver', $user->roles, true)); }
                function __(string $text, string $domain = 'default'): string { return $text; }
                function esc_html(mixed $text): string { return htmlspecialchars((string) $text, ENT_QUOTES); }
                function esc_html__(string $text, string $domain = 'default'): string { return $text; }
                function esc_url(mixed $url): string { return (string) $url; }
                function error_log(string $message): bool { $GLOBALS['pa_log'][] = $message; return true; }
            }
            PHP);
        $GLOBALS['pa_users'] = $GLOBALS['pa_logins'] = $GLOBALS['pa_inserted'] = $GLOBALS['pa_destroyed'] = [];
    }

    public function testInvitingANewAddressCreatesAPortalOnlyAccountLinksItAndQueuesAThreeDayLink(): void
    {
        $GLOBALS['pa_logins'] = ['office'];

        self::assertSame(['wp_user_id' => 90, 'created' => true], $this->accounts()->invite(self::OFFICE, 'Parish office'));
        $inserted = $GLOBALS['pa_inserted'][0];
        self::assertSame(['office-2', self::OFFICE, 'Parish office', 'parish_contact'], [$inserted['user_login'], $inserted['user_email'], $inserted['display_name'], $inserted['role']]);
        self::assertSame([[self::OFFICE, 90]], $this->linked);
        self::assertSame([self::OFFICE, 'You are invited to My events'], [$this->mail[0]->recipient, $this->mail[0]->subject]);
        self::assertSame('2026-10-15 09:00:00', $this->issued[0]->expiresAt->format('Y-m-d H:i:s'));
        self::assertTrue($this->issued[0]->binding->equals(new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', 90, self::OFFICE)));
        self::assertSame(PortalAccounts::PORTAL, $this->accounts()->status(self::OFFICE));
    }

    public function testADeanIsGivenTheContactRoleAndAStaffAccountIsRefused(): void
    {
        $dean = new \WP_User(42, self::OFFICE);
        $dean->roles = ['deanery_approver'];
        $dean->caps = ['deanery_approver' => true];
        $GLOBALS['pa_users'] = [$dean];

        self::assertSame(['wp_user_id' => 42, 'created' => false], $this->accounts()->invite(self::OFFICE, ''));
        self::assertSame(['deanery_approver', 'parish_contact'], $dean->roles);
        self::assertSame([], $GLOBALS['pa_inserted']);

        $editor = new \WP_User(43, 'editor@parish.example.test');
        $editor->roles = ['editor'];
        $editor->caps = ['editor' => true, 'edit_posts' => true];
        $GLOBALS['pa_users'][] = $editor;
        self::assertSame(PortalAccounts::OTHER, $this->accounts()->status('editor@parish.example.test'));
        self::assertSame(PortalAccounts::NONE, $this->accounts()->status('nobody@parish.example.test'));
        try {
            $this->accounts()->invite('editor@parish.example.test', '');
            self::fail('A staff account must never get a sign-in link.');
        } catch (DomainException $refused) {
            self::assertStringContainsString('cannot use sign-in links', $refused->getMessage());
        }
        self::assertSame(['editor'], $editor->roles);
        self::assertCount(1, $this->mail);
    }

    public function testAnInvitationThatCannotBeQueuedIsReported(): void
    {
        $this->mailStatus = MailQueueStatus::FAILED;

        $this->expectExceptionMessage('the invitation email could not be queued');
        try {
            $this->accounts()->invite(self::OFFICE, '');
        } finally {
            self::assertSame(['[ADCT Parish Intake] A sign-in link could not be queued (failed).'], $GLOBALS['pa_log']);
        }
    }

    public function testLogOutEverywhereEndsEverySessionAndKillsUnusedLinks(): void
    {
        $contact = new \WP_User(90, self::OFFICE);
        $contact->roles = ['parish_contact'];
        $contact->caps = ['parish_contact' => true];
        $GLOBALS['pa_users'] = [$contact];

        self::assertSame(['wp_user_id' => 90, 'revoked_links' => 2], $this->accounts()->signOutEverywhere(self::OFFICE));
        self::assertSame([90], $GLOBALS['pa_destroyed']);
        self::assertSame([[[ActionTokenPurpose::LOGIN], 'user', [90]]], $this->revoked);

        $contact->roles = ['administrator'];
        $contact->caps = ['administrator' => true, 'manage_options' => true];
        $this->expectException(DomainException::class);
        try {
            $this->accounts()->signOutEverywhere(self::OFFICE);
        } finally {
            self::assertSame([90], $GLOBALS['pa_destroyed'], "An administrator's sessions are never touched from here.");
        }
    }

    private function accounts(): PortalAccounts
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-10-12 09:00:00');
            }
        };
        $store = new class ($this->issued, $this->revoked) extends ActionTokenStore {
            /** @param list<ActionTokenRecord> $issued @param list<mixed> $revoked */
            public function __construct(private array &$issued, private array &$revoked)
            {
            }

            public function create(ActionTokenRecord $record): void
            {
                $this->issued[] = $record;
            }

            public function revoke(array $purposes, string $subjectType, array $subjectIds, DateTimeImmutable $now): int
            {
                $this->revoked[] = [$purposes, $subjectType, $subjectIds];

                return 2;
            }
        };
        $tokens = new ActionTokenService($store, $clock);
        $limits = new class extends ActionTokenRateLimitStore {
            public function __construct()
            {
            }
        };
        $mailer = new class ($this->mail, $this->mailStatus) implements MailerInterface {
            /** @param list<OutboundEmail> $mail */
            public function __construct(private array &$mail, private MailQueueStatus &$status)
            {
            }

            public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
            {
                $this->mail[] = $email;

                return new MailQueueEnqueueResult(1, $this->status, false);
            }
        };
        $contacts = new class ($this->linked) extends ParishContactRepository {
            /** @param list<array{0: string, 1: int}> $linked */
            public function __construct(private array &$linked)
            {
            }

            public function linkAccount(string $email, int $userId, string $timestamp): int
            {
                $this->linked[] = [$email, $userId];

                return 1;
            }
        };

        return new PortalAccounts(
            $contacts,
            new MagicLinkLoginRequestPage($tokens, new ActionTokenRateLimiter($limits, $clock, str_repeat('k', 32)), $mailer, $clock),
            $tokens,
            $clock
        );
    }
}
