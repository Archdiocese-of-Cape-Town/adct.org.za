<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../../Support/WordPressAuthDoubles.php';
}

/**
 * WordPress for src/Review/Login, read live from globals so a test can change an account
 * between the GET and the POST:
 *   adct_login_users  lowercase address => \WP_User
 *   adct_login_caps   user ID => list<string>
 */
namespace ADCT\ParishIntake\Review\Login {
    final class LoginTestDied extends \RuntimeException
    {
    }

    function get_user_by(string $field, mixed $value): ?\WP_User
    {
        return $field === 'email' ? ($GLOBALS['adct_login_users'][strtolower(trim((string) $value))] ?? null) : null;
    }

    function user_can(\WP_User $user, string $capability): bool
    {
        return in_array($capability, $GLOBALS['adct_login_caps'][$user->ID] ?? [], true);
    }

    function wp_set_auth_cookie(int $userId, bool $remember = false): void
    {
        $GLOBALS['adct_login_cookies'][] = [$userId, $remember];
    }

    function add_shortcode(string $tag, callable $callback): void
    {
        $GLOBALS['adct_test_shortcodes'][$tag] = $callback;
    }

    function wp_die(string $message = '', string $title = '', array $args = []): void
    {
        $GLOBALS['adct_login_died'] = ['message' => $message, 'title' => $title, 'status' => (int) ($args['response'] ?? 500)];
        throw new LoginTestDied();
    }

    function admin_url(string $path = ''): string
    {
        return 'https://example.test/wp-admin/' . $path;
    }

    function error_log(string $message): bool
    {
        $GLOBALS['adct_login_errors'][] = $message;
        return true;
    }

    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }

    function esc_html__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    function esc_html(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    function esc_attr(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    function esc_url(mixed $url): string
    {
        return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8');
    }

    function wp_unslash(mixed $value): mixed
    {
        return is_string($value) ? stripslashes($value) : $value;
    }

    function sanitize_text_field(string $value): string
    {
        return trim(strip_tags($value));
    }

    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }

    function sanitize_email(string $email): string
    {
        return trim((string) filter_var(trim($email), FILTER_SANITIZE_EMAIL));
    }

    function is_email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Review\Login {
    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Mail\MailerInterface;
    use ADCT\ParishIntake\Infra\Mail\MailPriority;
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
    use ADCT\ParishIntake\Review\Login\LoginHandler;
    use ADCT\ParishIntake\Review\Login\LoginTestDied;
    use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
    use DateTimeImmutable;
    use DomainException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /** ADR 0007 magic-link sign-in: who may get a link, the request form, and the link itself. */
    final class MagicLinkLoginTest extends TestCase
    {
        private const DEAN = 'dean@example.test';

        /** @var list<OutboundEmail> */
        private array $mail = [];
        private MailQueueStatus $mailStatus = MailQueueStatus::QUEUED;
        /** @var list<array{limit: int}> */
        private array $consumed = [];
        /** @var array<int, bool> limit => allowed */
        private array $allowed = [];
        /** @var list<ActionTokenRecord> */
        private array $issued = [];

        protected function setUp(): void
        {
            $_POST = $_GET = [];
            unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
            $GLOBALS['adct_login_users'] = $GLOBALS['adct_login_caps'] = $GLOBALS['adct_login_cookies'] = [];
            $GLOBALS['adct_login_errors'] = $GLOBALS['adct_test_shortcodes'] = $GLOBALS['adct_test_blocks'] = [];
            $GLOBALS['adct_login_died'] = null;
            $this->account(self::DEAN, 42, ['deanery_approver'], [Capabilities::APPROVE_DEANERY, 'read']);
        }

        protected function tearDown(): void
        {
            $_POST = $_GET = [];
            unset($_SERVER['REMOTE_ADDR']);
            foreach (['users', 'caps', 'cookies', 'errors', 'died'] as $key) {
                unset($GLOBALS['adct_login_' . $key]);
            }
        }

        // --- Who may sign in by link (fix: never staff, ADR 0007) ---

        public function testAPortalDeanResolvesAtIssueAndAtUse(): void
        {
            self::assertSame(42, LoginHandler::portalUser(self::DEAN)?->ID);
            self::assertSame(42, LoginHandler::portalUser(' DEAN@example.test ', 42)?->ID);
        }

        /** @return iterable<string, array{0: list<string>, 1: list<string>, 2?: list<string>}> */
        public static function refusedAccounts(): iterable
        {
            $dean = [Capabilities::APPROVE_DEANERY, 'read'];
            yield 'administrator' => [['administrator'], [...$dean, 'manage_options', 'edit_posts', Capabilities::REVIEW]];
            yield 'editor' => [['editor'], [...$dean, 'edit_posts', Capabilities::REVIEW]];
            yield 'intake reviewer' => [['adct_pi_intake_reviewer'], [Capabilities::REVIEW, 'read']];
            yield 'dean who is also an editor' => [['deanery_approver', 'editor'], [...$dean, 'edit_posts']];
            yield 'dean granted edit_posts directly' => [['deanery_approver'], [...$dean, 'edit_posts']];
            yield 'dean granted manage_options directly' => [['deanery_approver'], [...$dean, 'manage_options']];
            yield 'dean granted the review capability' => [['deanery_approver'], [...$dean, Capabilities::REVIEW]];
            yield 'dean who also manages settings' => [['deanery_approver'], [...$dean, Capabilities::MANAGE_SETTINGS]];
            yield 'parish contact who is also an editor' => [['parish_contact', 'editor'], ['read', 'edit_posts']];
            yield 'subscriber with no portal role' => [['subscriber'], ['read']];
            yield 'no roles at all' => [[], $dean];
            yield 'dean granted promote_users on the account' => [['deanery_approver'], $dean, ['promote_users']];
            yield 'dean granted edit_users on the account' => [['deanery_approver'], $dean, ['edit_users']];
        }

        /** @param list<string> $roles @param list<string> $caps @param list<string> $grants */
        #[DataProvider('refusedAccounts')]
        public function testStaffAndNonApproversGetNoLinkAndCannotUseOne(array $roles, array $caps, array $grants = []): void
        {
            $this->account(self::DEAN, 42, $roles, [...$caps, ...$grants], 0, $grants);
            $handler = new LoginHandler();

            self::assertNull(LoginHandler::portalUser(self::DEAN));
            self::assertNull($handler->preview($this->binding()));
            $this->submit(self::DEAN);
            self::assertSame([], $this->mail, 'No link may be mailed to this account.');
            $this->expectException(DomainException::class);
            try {
                $handler->perform($this->binding());
            } finally {
                self::assertSame([], $GLOBALS['adct_login_cookies']);
            }
        }

        public function testADeanWhoIsAlsoAParishContactMaySignIn(): void
        {
            $this->account(self::DEAN, 42, ['parish_contact', 'deanery_approver'], [Capabilities::APPROVE_DEANERY]);

            self::assertNotNull(LoginHandler::portalUser(self::DEAN));
        }

        /** ADR 0028: a parish contact signs in to My events, with wording of its own. */
        public function testAParishContactMaySignInToMyEvents(): void
        {
            $this->account(self::DEAN, 42, ['parish_contact'], ['read']);
            $handler = new LoginHandler();

            self::assertSame(42, LoginHandler::portalUser(self::DEAN)?->ID);
            self::assertSame('Log in to My events', $handler->preview($this->binding())?->title);
            self::assertStringContainsString('My events', $handler->perform($this->binding())->message);
            self::assertSame([[42, true]], $GLOBALS['adct_login_cookies']);
            $this->submit(self::DEAN);
            self::assertSame('Your sign-in link for My events', $this->mail[0]->subject ?? null);
        }

        public function testADeactivatedUnknownOrMovedAccountIsRefused(): void
        {
            self::assertNull(LoginHandler::portalUser('stranger@example.test'));
            self::assertNull(LoginHandler::portalUser(self::DEAN, 43), 'The token names another user.');

            $GLOBALS['adct_login_users'][self::DEAN]->user_email = 'new@example.test';
            self::assertNull(LoginHandler::portalUser(self::DEAN), 'The account has moved to another address.');

            $this->account(self::DEAN, 42, ['deanery_approver'], [Capabilities::APPROVE_DEANERY], 1);
            self::assertNull(LoginHandler::portalUser(self::DEAN), 'The account is deactivated.');

            $this->account(self::DEAN, 0, ['deanery_approver'], [Capabilities::APPROVE_DEANERY]);
            self::assertNull(LoginHandler::portalUser(self::DEAN), 'User 0 is nobody.');
        }

        // --- The link (LoginHandler) ---

        public function testAGetShowsALogInPageAndSignsNobodyIn(): void
        {
            $handler = new LoginHandler();
            $preview = $handler->preview($this->binding());

            self::assertSame(ActionTokenPurpose::LOGIN, $handler->purpose());
            self::assertNotNull($preview);
            self::assertTrue($preview->actionable);
            self::assertSame('Log in', $preview->submitLabel);
            self::assertSame([], $GLOBALS['adct_login_cookies']);
        }

        public function testThePostSignsTheDeanInWithARememberedCookie(): void
        {
            $outcome = (new LoginHandler())->perform($this->binding());

            self::assertSame([[42, true]], $GLOBALS['adct_login_cookies']);
            self::assertStringContainsString('signed in', $outcome->message);
        }

        public function testTheAccountIsReReadBetweenTheGetAndThePost(): void
        {
            $handler = new LoginHandler();
            self::assertNotNull($handler->preview($this->binding()));

            $GLOBALS['adct_login_caps'][42] = ['read'];

            $this->expectException(DomainException::class);
            $handler->perform($this->binding());
        }

        // --- The request form (fix: reachable when signed out, neutral answer) ---

        /** No nonce, so a page-cached copy of the form never goes stale. */
        public function testTheFormPostsToAdminPostWithTheActionAndNoNonce(): void
        {
            $html = $this->page()->render();

            self::assertStringContainsString('method="post" action="https://example.test/wp-admin/admin-post.php"', $html);
            self::assertStringContainsString('name="action" value="' . MagicLinkLoginRequestPage::ACTION . '"', $html);
            self::assertStringNotContainsString('_wpnonce', $html);
            self::assertStringContainsString('name="adct_pi_email"', $html);
        }

        public function testAKnownDeanAndAnUnknownAddressGetTheSameAnswer(): void
        {
            $known = $this->submit(self::DEAN);
            self::assertCount(1, $this->mail);
            $unknown = $this->submit('stranger@example.test');
            $malformed = $this->submit('not-an-address');
            $empty = $this->submit('');

            self::assertSame($unknown, $known);
            self::assertSame($unknown, $malformed);
            self::assertSame($unknown, $empty);
            self::assertSame(200, $known['status']);
            self::assertCount(1, $this->mail);
            foreach (['not found', 'no account', 'unknown address'] as $leak) {
                self::assertStringNotContainsStringIgnoringCase($leak, $known['message']);
            }
        }

        public function testAMalformedAddressNeverReachesTheLimiter(): void
        {
            $this->submit('not-an-address');

            self::assertSame([], $this->consumed);
        }

        public function testTheLinkIsQueuedAtLoginPriorityWithATokenDerivedKey(): void
        {
            $this->submit(self::DEAN);
            $mail = $this->mail[0];

            self::assertSame(self::DEAN, $mail->recipient);
            self::assertSame('Your sign-in link for the parish approval queue', $mail->subject);
            self::assertSame(MailPriority::LOGIN_OR_CONFIRMATION, $mail->priority);
            self::assertStringContainsString('expires in 30 minutes', $mail->textBody);
            self::assertMatchesRegularExpression('/\Amagic-link-login:[a-f0-9]{64}\z/', (string) $mail->groupKey);
            self::assertStringNotContainsString(self::DEAN, (string) $mail->groupKey);
            preg_match('/\n\n(\S+)\z/', $mail->textBody, $url);
            self::assertStringContainsString('href="' . htmlspecialchars($url[1], ENT_QUOTES) . '"', $mail->htmlBody);
        }

        /** ADR 0029: an administrator's invitation is a single-use sign-in link that lasts 72 hours, not 30 minutes. */
        public function testAnInvitationIsASignInLinkThatLastsThreeDays(): void
        {
            $this->account('office@parish.example.test', 51, ['parish_contact'], ['read']);

            self::assertTrue($this->page()->invite('office@parish.example.test'));
            $mail = $this->mail[0];
            self::assertSame(['office@parish.example.test', 'You are invited to My events'], [$mail->recipient, $mail->subject]);
            self::assertSame(MailPriority::LOGIN_OR_CONFIRMATION, $mail->priority);
            self::assertStringContainsString('expires in 72 hours', $mail->textBody);
            self::assertSame('2026-10-15 09:00:00', $this->issued[0]->expiresAt->format('Y-m-d H:i:s'));
            self::assertTrue($this->issued[0]->binding->equals(new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', 51, 'office@parish.example.test')));
        }

        public function testAnInvitationIsRefusedForStaffAndReportsAQueueFailure(): void
        {
            $this->account(self::DEAN, 42, ['editor'], ['edit_posts']);
            self::assertFalse($this->page()->invite(self::DEAN));
            self::assertSame([], $this->mail);

            $this->account(self::DEAN, 42, ['parish_contact'], ['read']);
            $this->mailStatus = MailQueueStatus::FAILED;
            self::assertFalse($this->page()->invite(self::DEAN));
        }

        public function testAMailQueueFailureIsLoggedButAnsweredTheSame(): void
        {
            $this->mailStatus = MailQueueStatus::SUPPRESSED;

            self::assertSame(200, $this->submit(self::DEAN)['status']);
            self::assertCount(1, $GLOBALS['adct_login_errors']);
        }

        public function testAGetNeverRequestsALink(): void
        {
            $_GET['adct_pi_email'] = self::DEAN;

            $this->page()->render();

            self::assertSame([], $this->consumed);
            self::assertNull($GLOBALS['adct_login_died']);
        }

        // --- Rate limits (fix: a short per-address cooldown, per-IP limit kept) ---

        public function testAnAddressInItsCooldownIsAskedToWaitAMinuteAndIsNotLookedUp(): void
        {
            $this->allowed[1] = false;

            $died = $this->submit(self::DEAN);

            self::assertSame(429, $died['status']);
            self::assertStringContainsString('wait a minute', $died['message']);
            self::assertSame([], $this->mail);
        }

        public function testADeviceOverItsHourlyLimitIsAskedToWaitAnHour(): void
        {
            $this->allowed[ActionTokenRateLimiter::IP_REQUEST_LIMIT] = false;

            $died = $this->submit(self::DEAN);

            self::assertSame(429, $died['status']);
            self::assertStringContainsString('wait an hour', $died['message']);
        }

        /** Review finding: a flood of sign-in links must not use up the mail allowance that confirmations share. */
        public function testWhenTheSiteWideSignInCeilingIsUsedUpNoLinkIsQueuedAndTheVisitorIsToldItIsBusy(): void
        {
            $this->allowed[ActionTokenRateLimiter::LOGIN_HOURLY_LIMIT] = false;

            $died = $this->submit(self::DEAN);

            self::assertSame(429, $died['status']);
            self::assertStringContainsString('try again in a few minutes', $died['message']);
            self::assertSame([], $this->mail);
        }

        public function testTheLimiterUsesTheDeviceLimitTheCooldownAndTheSiteWideCeilingInThatOrder(): void
        {
            $this->submit(self::DEAN);

            self::assertSame(
                [ActionTokenRateLimiter::IP_REQUEST_LIMIT, 1, ActionTokenRateLimiter::LOGIN_HOURLY_LIMIT],
                array_column($this->consumed, 'limit'),
                'The device is checked before the address, the address before the shared ceiling.'
            );
        }

        // --- Block and notices ---

        public function testTheShortcodeAndTheBlockRenderTheSameForm(): void
        {
            $page = $this->page();
            $page->register();

            self::assertSame(
                ($GLOBALS['adct_test_shortcodes'][MagicLinkLoginRequestPage::SHORTCODE])(),
                ($GLOBALS['adct_test_blocks'][MagicLinkLoginRequestPage::BLOCK]['render_callback'])()
            );
        }

        public function testDeadLinkNoticesExplainWhatToDoAndUnknownCodesAreIgnored(): void
        {
            $_GET['adct_pi_login_error'] = 'expired';
            self::assertStringContainsString('has expired. Please request a new one.', $this->page()->render());
            $_GET['adct_pi_login_error'] = 'used';
            self::assertStringContainsString('already been used', $this->page()->render());
            $_GET['adct_pi_login_error'] = '"><script>alert(1)</script>';
            $html = $this->page()->render();
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringNotContainsString('adct-notice-error', $html);
        }

        /** @param list<string> $roles @param list<string> $caps @param list<string> $grants capabilities on the account itself */
        private function account(string $email, int $id, array $roles, array $caps, int $status = 0, array $grants = []): void
        {
            $user = new \WP_User($id, $email, $status);
            $user->roles = $roles;
            $user->caps = array_fill_keys([...$roles, ...$grants], true);
            $GLOBALS['adct_login_users'] = [strtolower($email) => $user];
            $GLOBALS['adct_login_caps'] = [$id => $caps];
        }

        private function binding(): ActionTokenBinding
        {
            return new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', 42, self::DEAN);
        }

        /** @return array{message: string, title: string, status: int} */
        private function submit(string $email): array
        {
            $_POST = ['adct_pi_email' => $email];
            return $this->handle();
        }

        /** @return array{message: string, title: string, status: int} */
        private function handle(): array
        {
            try {
                $this->page()->handleRequest();
            } catch (LoginTestDied) {
            }
            self::assertIsArray($GLOBALS['adct_login_died'], 'The request must end with a wp_die() page.');
            return $GLOBALS['adct_login_died'];
        }

        private function page(): MagicLinkLoginRequestPage
        {
            $clock = new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-10-12 09:00:00');
                }
            };
            $limits = new class ($this->consumed, $this->allowed) extends ActionTokenRateLimitStore {
                /** @param list<array{limit: int}> $consumed @param array<int, bool> $allowed */
                public function __construct(private array &$consumed, private array &$allowed)
                {
                }

                public function consume(string $scopeHash, DateTimeImmutable $windowStart, int $limit): bool
                {
                    $this->consumed[] = ['limit' => $limit];
                    return $this->allowed[$limit] ?? true;
                }
            };
            $tokens = new class ($this->issued) extends ActionTokenStore {
                /** @param list<ActionTokenRecord> $issued */
                public function __construct(private array &$issued)
                {
                }

                public function create(ActionTokenRecord $record): void
                {
                    $this->issued[] = $record;
                }

                public function findByHash(string $tokenHash): ?ActionTokenRecord
                {
                    return null;
                }

                public function consume(string $tokenHash, ActionTokenBinding $binding, DateTimeImmutable $now): bool
                {
                    return false;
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

            return new MagicLinkLoginRequestPage(
                new ActionTokenService($tokens, $clock),
                new ActionTokenRateLimiter($limits, $clock, str_repeat('k', 32)),
                $mailer,
                $clock
            );
        }
    }
}
