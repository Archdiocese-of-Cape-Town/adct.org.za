<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Doubles\Auth {

    require_once __DIR__ . '/../../../Support/WordPressAuthDoubles.php';
    require_once __DIR__ . '/../../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../../Support/ReviewAttachmentStubs.php';

    // Infra\Tokens forwards to these doubles (tests/Support/WordPressStubs.php).
    if (! function_exists('ADCT\ParishIntake\Tests\Doubles\Auth\wp_create_nonce')) {
        function wp_create_nonce(string $action): string
        {
            return 'nonce-for-' . $action;
        }
    }

    if (! function_exists('ADCT\ParishIntake\Tests\Doubles\Auth\wp_verify_nonce')) {
        function wp_verify_nonce(string $nonce, string $action): string|false
        {
            return $nonce === 'nonce-for-' . $action ? $nonce : false;
        }
    }

    if (! function_exists('ADCT\ParishIntake\Tests\Doubles\Auth\error_log')) {
        function error_log(string $message): bool
        {
            $GLOBALS['adct_endpoint_error_log'][] = $message;

            return true;
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Tokens {

    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Mail\MailerInterface;
    use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
    use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenActionHandlerInterface;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenHandlerRegistry;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenHttpResponse;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRenewalService;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
    use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
    use ADCT\ParishIntake\Review\Attachments\ActionTokenImageEndpoint;
    use ADCT\ParishIntake\Review\Attachments\OcrControl;
    use ADCT\ParishIntake\Review\Attachments\PreviewableImage;
    use ADCT\ParishIntake\Tests\Unit\Review\Attachments\KnownPosterImages;
    use DateTimeImmutable;
    use DateTimeZone;
    use DomainException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class ActionTokenEndpointTest extends TestCase
    {
        private EndpointTestClock $clock;
        private ActionTokenService $tokens;

        protected function setUp(): void
        {
            parent::setUp();

            $GLOBALS['adct_endpoint_error_log'] = [];
            $this->clock = new EndpointTestClock();
            $this->tokens = new ActionTokenService(new EndpointTestTokenStore(), $this->clock);
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_endpoint_error_log']);

            parent::tearDown();
        }

        public function testTokenPagesSendNoReferrerAndALockedDownContentSecurityPolicy(): void
        {
            $headers = $this->endpoint()->respond('GET', 'not-a-token', '', '', '', '203.0.113.5')->headers();

            self::assertSame('no-referrer', $headers['Referrer-Policy']);
            self::assertStringContainsString("default-src 'none'", $headers['Content-Security-Policy']);
            self::assertStringContainsString("frame-ancestors 'none'", $headers['Content-Security-Policy']);
            self::assertStringContainsString('no-store', $headers['Cache-Control']);
        }

        public function testAPageWithoutAPosterKeepsTheBarePolicy(): void
        {
            $token = $this->tokens->issue(new ActionTokenBinding(ActionTokenPurpose::APPROVE_EVENT, 'event_candidate', 6, 'dean@example.test'))->token();

            $response = $this->endpointWithPoster()->respond('GET', $token, '', '', '', '203.0.113.5');

            self::assertStringNotContainsString('adct-ocr', $response->body);
            self::assertSame(
                "default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'",
                $response->headers()['Content-Security-Policy']
            );
        }

        public function testThePosterPageAllowsExactlyWhatItReferences(): void
        {
            $token = $this->tokens->issue(new ActionTokenBinding(ActionTokenPurpose::APPROVE_EVENT, 'event_candidate', 5, 'dean@example.test'))->token();

            $response = $this->endpointWithPoster()->respond('GET', $token, '', '', '', '203.0.113.5');
            $policy = $response->headers()['Content-Security-Policy'];

            // default-src 'none' used to block the stylesheet, both scripts and the poster itself.
            self::assertSame(
                "default-src 'none'; img-src 'self'; style-src https://adct.example.test/wp-content/plugins/adct-parish-intake/assets/ocr.css; "
                . 'script-src https://adct.example.test/wp-content/plugins/adct-parish-intake/assets/ocr-settings.js '
                . 'https://adct.example.test/wp-content/plugins/adct-parish-intake/assets/ocr.js '
                . "https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/ https://cdn.jsdelivr.net/npm/tesseract.js-core@5.1.1/ 'wasm-unsafe-eval'; "
                . "worker-src blob:; connect-src 'self' https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/ "
                . 'https://cdn.jsdelivr.net/npm/tesseract.js-core@5.1.1/ https://cdn.jsdelivr.net/npm/@tesseract.js-data/eng@1.0.0/; '
                . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'",
                $policy
            );
            self::assertStringContainsString('<img class="adct-ocr__preview"', $response->body);
            self::assertStringNotContainsString('<script>', $response->body, 'no inline script');
            self::assertStringNotContainsString('style=', $response->body, 'no inline style');
            self::assertSame(0, preg_match('/\son[a-z]+=/i', $response->body), 'no inline handler');

            preg_match_all('/<(link|script|img|form)\b[^>]*?\s(href|src|action)="([^"]+)"/', $response->body, $references, PREG_SET_ORDER);
            preg_match_all('/data-image-url="([^"]+)"/', $response->body, $fetched);
            $kinds = array_count_values(array_column($references, 1));
            self::assertSame(['link' => 1, 'script' => 2, 'img' => 1, 'form' => 1], $kinds);
            foreach ([...array_column($references, 3), ...$fetched[1]] as $url) {
                self::assertStringStartsWith('https://adct.example.test/', html_entity_decode($url), 'every reference is covered by \'self\'');
            }
            self::assertStringContainsString('adct_token_image=11', $fetched[1][0]);
        }

        public function testAPageCannotLoosenTheFixedDirectives(): void
        {
            $headers = (new ActionTokenHttpResponse(200, '', [], ['default-src' => '*', 'form-action' => '*', 'img-src' => "'self'"]))->headers();

            self::assertSame(
                "default-src 'none'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'",
                $headers['Content-Security-Policy']
            );
        }

        /** #226: the sender's display name reaches this page, and anyone can write one. */
        public function testPreviewDetailsAreEscaped(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::REVERT_CHANGE);
            $handler->details = ['Submitted by: office@example.test (<script>alert(1)</script>)'];

            $body = $this->endpoint($handler)->respond('GET', $this->issue(ActionTokenPurpose::REVERT_CHANGE), '', '', '', '203.0.113.5')->body;

            self::assertStringContainsString('(&lt;script&gt;alert(1)&lt;/script&gt;)', $body);
            self::assertStringNotContainsString('<script>alert', $body);
        }

        public function testGetShowsThePreviewWithoutConsumingTheToken(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::LOGIN);
            $token = $this->issue(ActionTokenPurpose::LOGIN);

            $response = $this->endpoint($handler)->respond('GET', $token, '', '', '', '203.0.113.5');

            self::assertSame(200, $response->statusCode);
            self::assertStringContainsString('Event preview', $response->body);
            self::assertStringContainsString('nonce-for-adct_pi_action_token_perform_', $response->body);
            self::assertSame(0, $handler->performed);
            self::assertSame(ActionTokenStatus::VALID, $this->tokens->inspect($token)->status);
        }

        public function testAnUnhandledPurposeLogsThePurposeAndActionsNothing(): void
        {
            $response = $this->endpoint()->respond('GET', $this->issue(ActionTokenPurpose::LOGIN), '', '', '', '203.0.113.5');

            self::assertSame(200, $response->statusCode);
            self::assertStringContainsString('This link is not available', $response->body);
            self::assertStringNotContainsString('<form', $response->body);
            self::assertCount(1, $GLOBALS['adct_endpoint_error_log']);
            self::assertStringContainsString('"login"', $GLOBALS['adct_endpoint_error_log'][0]);
            self::assertStringContainsString('no registered handler', $GLOBALS['adct_endpoint_error_log'][0]);
        }

        #[DataProvider('allPurposes')]
        public function testEveryUnhandledPurposeIsNamedInItsOwnLogLine(ActionTokenPurpose $purpose): void
        {
            $this->endpoint()->respond('GET', $this->issue($purpose), '', '', '', '203.0.113.5');

            self::assertStringContainsString('"' . $purpose->value . '"', $GLOBALS['adct_endpoint_error_log'][0] ?? '');
        }

        /** @return array<string, array{0: ActionTokenPurpose}> */
        public static function allPurposes(): array
        {
            $purposes = [];
            foreach (ActionTokenPurpose::cases() as $purpose) {
                $purposes[$purpose->value] = [$purpose];
            }

            return $purposes;
        }

        public function testSubmittingAnUnhandledPurposeLeavesTheTokenUsable(): void
        {
            $token = $this->issue(ActionTokenPurpose::REVERT_CHANGE);

            $response = $this->post($this->endpoint(), $token);

            self::assertStringContainsString('This link is not available', $response->body);
            self::assertStringContainsString('"revert_change"', $GLOBALS['adct_endpoint_error_log'][0]);
            self::assertSame(ActionTokenStatus::VALID, $this->tokens->inspect($token)->status);
        }

        public function testAPostWithoutAValidNonceIsRefusedBeforeThePurposeIsRead(): void
        {
            $token = $this->issue(ActionTokenPurpose::REVERT_CHANGE);

            $response = $this->post($this->endpoint(), $token, 'wrong-nonce');

            self::assertSame(403, $response->statusCode);
            self::assertSame([], $GLOBALS['adct_endpoint_error_log']);
            self::assertSame(ActionTokenStatus::VALID, $this->tokens->inspect($token)->status);
        }

        public function testANonAtomicActionConsumesTheTokenOnceAndShowsTheOutcome(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::LOGIN);
            $endpoint = $this->endpoint($handler);
            $token = $this->issue(ActionTokenPurpose::LOGIN);

            $first = $this->post($endpoint, $token);
            $second = $this->post($endpoint, $token);

            self::assertStringContainsString('Response recorded', $first->body);
            self::assertStringContainsString('This link has already been used', $second->body);
            self::assertSame(1, $handler->performed);
        }

        /** Fix: perform() on the non-atomic path threw past the endpoint, a 500 after the token was spent. */
        public function testANonAtomicHandlerThatRefusesShowsItsOwnMessage(): void
        {
            $handler = new EndpointTestHandler(
                ActionTokenPurpose::LOGIN,
                new DomainException('This login link is no longer valid. The account may have been deactivated.')
            );
            $token = $this->issue(ActionTokenPurpose::LOGIN);

            $response = $this->post($this->endpoint($handler), $token);

            self::assertSame(409, $response->statusCode);
            self::assertStringContainsString('This link can no longer be used', $response->body);
            self::assertStringContainsString('This login link is no longer valid. The account may have been deactivated.', $response->body);
            self::assertStringNotContainsString('This event cannot be changed', $response->body);
            self::assertSame(ActionTokenStatus::USED, $this->tokens->inspect($token)->status);
        }

        /** The token is already spent, so the failure page must offer a new link, never claim a retry is safe. */
        public function testANonAtomicHandlerThatFailsOffersANewLinkAndLogs(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::CONFIRM, new RuntimeException('database gone'));
            $endpoint = $this->endpoint($handler);
            $token = $this->issue(ActionTokenPurpose::CONFIRM);

            $response = $this->post($endpoint, $token);
            $retry = $this->post($endpoint, $token);

            self::assertSame(503, $response->statusCode);
            self::assertStringContainsString('The action could not be completed', $response->body);
            self::assertStringContainsString('Send me a new link', $response->body);
            self::assertStringNotContainsString('retrying is safe', $response->body);
            self::assertStringNotContainsString('database gone', $response->body);
            self::assertSame(
                ['[ADCT Parish Intake] Action token action failed (RuntimeException).'],
                $GLOBALS['adct_endpoint_error_log']
            );
            self::assertStringContainsString('This link has already been used', $retry->body);
            self::assertStringContainsString('Send me a new link', $retry->body);
            self::assertStringNotContainsString('retrying is safe', $retry->body);
            self::assertSame(1, $handler->performed);
        }

        public function testAUsedApprovalLinkStillShowsItsPageUntilItExpires(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::APPROVE_EVENT);
            $endpoint = $this->endpoint($handler);
            $token = $this->issue(ActionTokenPurpose::APPROVE_EVENT);
            $this->post($endpoint, $token);

            $used = $endpoint->respond('GET', $token, '', '', '', '203.0.113.5');

            self::assertStringContainsString('Event preview', $used->body);
            self::assertStringContainsString('submitter@example.test', $used->body);
        }

        /** Fix: a used approve/reject link kept showing event details and the submitter's email after expiry. */
        public function testAUsedApprovalLinkPastItsExpiryShowsNothingSensitive(): void
        {
            $handler = new EndpointTestHandler(ActionTokenPurpose::APPROVE_EVENT);
            $endpoint = $this->endpoint($handler);
            $token = $this->issue(ActionTokenPurpose::APPROVE_EVENT);
            $this->post($endpoint, $token);
            $this->clock->advance('+15 days');
            $previews = $handler->previews;

            $get = $endpoint->respond('GET', $token, '', '', '', '203.0.113.5');
            $post = $this->post($endpoint, $token);

            foreach ([$get, $post] as $response) {
                self::assertStringContainsString('This link has expired', $response->body);
                self::assertStringNotContainsString('Event preview', $response->body);
                self::assertStringNotContainsString('submitter@example.test', $response->body);
            }
            self::assertSame($previews, $handler->previews, 'An expired link must not ask the handler for details.');
            self::assertSame(0, $handler->recovered);
        }

        public function testAnExpiredLinkOffersARenewalForm(): void
        {
            $token = $this->issue(ActionTokenPurpose::CONFIRM);
            $this->clock->advance('+15 days');

            $response = $this->endpoint(new EndpointTestHandler(ActionTokenPurpose::CONFIRM))
                ->respond('GET', $token, '', '', '', '203.0.113.5');

            self::assertStringContainsString('This link has expired', $response->body);
            self::assertStringContainsString('Send me a new link', $response->body);
            self::assertStringContainsString('nonce-for-adct_pi_action_token_renew_', $response->body);
        }

        /** A sign-in link is never renewed here, where the portal-only check and login limits would be skipped. */
        public function testAnExpiredSignInLinkPointsToTheSignInFormInsteadOfRenewing(): void
        {
            $token = $this->issue(ActionTokenPurpose::LOGIN);
            $this->clock->advance('+31 minutes');
            $endpoint = $this->endpoint(new EndpointTestHandler(ActionTokenPurpose::LOGIN));

            $get = $endpoint->respond('GET', $token, '', '', '', '203.0.113.5');
            $renew = $endpoint->respond('POST', '', $token, 'renew', 'nonce-for-adct_pi_action_token_renew_' . hash('sha256', $token), '203.0.113.5');

            self::assertStringNotContainsString('Send me a new link', $get->body);
            self::assertStringContainsString('sign-in page', $get->body);
            self::assertStringNotContainsString('Link request received', $renew->body);
        }

        private function endpoint(?ActionTokenActionHandlerInterface $handler = null): ActionTokenEndpoint
        {
            return new ActionTokenEndpoint(
                $this->tokens,
                new ActionTokenHandlerRegistry($handler === null ? [] : [$handler]),
                new ActionTokenRenewalService(
                    $this->tokens,
                    new ActionTokenRateLimiter(new EndpointTestRateLimitStore(), $this->clock, str_repeat('k', 32)),
                    new EndpointTestMailer()
                )
            );
        }

        /** Candidate 5 came from message 42, which has a poster; candidate 6 has no source message. */
        private function endpointWithPoster(): ActionTokenEndpoint
        {
            $storage = str_repeat('a', 64) . '.jpg';
            $plugin = 'https://adct.example.test/wp-content/plugins/adct-parish-intake/assets/';

            return new ActionTokenEndpoint(
                $this->tokens,
                new ActionTokenHandlerRegistry([new EndpointTestHandler(ActionTokenPurpose::APPROVE_EVENT)]),
                new ActionTokenRenewalService(
                    $this->tokens,
                    new ActionTokenRateLimiter(new EndpointTestRateLimitStore(), $this->clock, str_repeat('k', 32)),
                    new EndpointTestMailer()
                ),
                new ActionTokenImageEndpoint(
                    $this->tokens,
                    new KnownPosterImages([new PreviewableImage(11, 42, 'poster.jpg', $storage, 'image/jpeg', 100)], [5 => 42]),
                    new PrivateStorage(sys_get_temp_dir())
                ),
                new OcrControl($plugin . 'ocr.js', $plugin . 'ocr.css', $plugin . 'ocr-settings.js')
            );
        }

        private function post(ActionTokenEndpoint $endpoint, string $token, ?string $nonce = null): ActionTokenHttpResponse
        {
            $nonce ??= 'nonce-for-adct_pi_action_token_perform_' . hash('sha256', $token);

            return $endpoint->respond('POST', '', $token, 'perform', $nonce, '203.0.113.5');
        }

        private function issue(ActionTokenPurpose $purpose): string
        {
            return $this->tokens->issue(new ActionTokenBinding($purpose, 'user', 7, 'person@example.test'))->token();
        }
    }

    /** A non-atomic handler; APPROVE_EVENT also exercises the used-decision preview. */
    final class EndpointTestHandler implements ActionTokenActionHandlerInterface
    {
        public int $previews = 0;
        public int $performed = 0;
        public int $recovered = 0;
        /** @var list<string> */
        public array $details = [];

        public function __construct(private ActionTokenPurpose $purpose, private ?\Throwable $failure = null)
        {
        }

        public function purpose(): ActionTokenPurpose
        {
            return $this->purpose;
        }

        public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
        {
            ++$this->previews;

            return new ActionTokenPreview('Event preview', 'Submitted by submitter@example.test', 'Go', $this->details);
        }

        public function perform(ActionTokenBinding $binding): ActionTokenOutcome
        {
            ++$this->performed;

            if ($this->failure !== null) {
                throw $this->failure;
            }

            return new ActionTokenOutcome('Done.');
        }
    }

    final class EndpointTestTokenStore extends ActionTokenStore
    {
        public function __construct()
        {
        }

        /** @var array<string, ActionTokenRecord> */
        private array $records = [];

        public function create(ActionTokenRecord $record): void
        {
            $this->records[$record->tokenHash] = $record;
        }

        public function findByHash(string $tokenHash): ?ActionTokenRecord
        {
            return $this->records[$tokenHash] ?? null;
        }

        public function consume(string $tokenHash, ActionTokenBinding $binding, DateTimeImmutable $now): bool
        {
            $record = $this->records[$tokenHash] ?? null;

            if ($record === null || $record->usedAt !== null || ! $record->binding->equals($binding)) {
                return false;
            }

            $this->records[$tokenHash] = new ActionTokenRecord(
                $record->tokenHash,
                $record->binding,
                $record->expiresAt,
                $now,
                $record->createdAt
            );

            return true;
        }
    }

    final class EndpointTestRateLimitStore extends ActionTokenRateLimitStore
    {
        public function __construct()
        {
        }

        public function consume(string $scopeHash, DateTimeImmutable $windowStart, int $limit): bool
        {
            return true;
        }
    }

    final class EndpointTestMailer implements MailerInterface
    {
        /** @var list<OutboundEmail> */
        public array $sent = [];

        public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
        {
            $this->sent[] = $email;

            return new MailQueueEnqueueResult(count($this->sent), MailQueueStatus::QUEUED, false);
        }
    }

    final class EndpointTestClock implements ClockInterface
    {
        private DateTimeImmutable $instant;

        public function __construct()
        {
            $this->instant = new DateTimeImmutable('2026-09-25 02:00:00', new DateTimeZone('Africa/Johannesburg'));
        }

        public function now(): DateTimeImmutable
        {
            return $this->instant;
        }

        public function advance(string $interval): void
        {
            $this->instant = $this->instant->modify($interval);
        }
    }
}
