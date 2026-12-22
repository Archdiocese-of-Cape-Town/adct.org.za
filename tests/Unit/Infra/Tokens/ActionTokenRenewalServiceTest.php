<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Tokens;

require_once __DIR__ . '/../../../Support/WordPressAuthDoubles.php';
require_once __DIR__ . '/../../../Support/WordPressStubs.php';

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenDeliveryException;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRenewalService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRenewalStatus;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class ActionTokenRenewalServiceTest extends TestCase
{
    private RenewalServiceTestClock $clock;
    private RenewalServiceTokenStore $store;
    private ActionTokenService $tokens;
    private RenewalServiceMailer $mailer;

    protected function setUp(): void
    {
        $this->clock = new RenewalServiceTestClock();
        $this->store = new RenewalServiceTokenStore();
        $this->tokens = new ActionTokenService($this->store, $this->clock);
        $this->mailer = new RenewalServiceMailer();
    }

    public function testAnExpiredTokenMailsANewLinkToTheOriginalAddress(): void
    {
        $expired = $this->tokens->issue($this->binding(), $this->clock->now()->modify('+1 minute'));
        $this->clock->advance('+1 minute');

        self::assertSame(ActionTokenRenewalStatus::REQUESTED, $this->service()->request($expired->token(), '203.0.113.5'));

        self::assertCount(1, $this->mailer->sent);
        $email = $this->mailer->sent[0];
        self::assertSame('events@example.test', $email->recipient);
        self::assertSame('Your new secure action link', $email->subject);
        self::assertSame(MailPriority::LOGIN_OR_CONFIRMATION, $email->priority);
        self::assertSame(1, preg_match('/adct_token=([A-Za-z0-9_-]{43})/', $email->textBody, $match));
        $newToken = $match[1];
        self::assertNotSame($expired->token(), $newToken);
        self::assertSame(ActionTokenStatus::VALID, $this->tokens->inspect($newToken)->status);
        self::assertEquals($this->binding(), $this->tokens->inspect($newToken)->binding);
        self::assertSame('action-token-renewal:' . hash('sha256', $newToken), $email->groupKey);
        self::assertStringContainsString('https://adct.example.test/?adct_action_token=1&amp;adct_token=' . $newToken, $email->htmlBody);
        self::assertStringContainsString('It can be used once and expires automatically.', $email->htmlBody);
    }

    public function testAUsedTokenCanAskForANewLink(): void
    {
        $used = $this->tokens->issue($this->binding());
        $this->tokens->consume($used->token(), $this->binding());

        self::assertSame(ActionTokenRenewalStatus::REQUESTED, $this->service()->request($used->token(), '203.0.113.5'));
        self::assertCount(1, $this->mailer->sent);
    }

    public function testValidAndInvalidTokensAreNotEligible(): void
    {
        $issued = $this->tokens->issue($this->binding());

        self::assertSame(ActionTokenRenewalStatus::NOT_ELIGIBLE, $this->service()->request($issued->token(), '203.0.113.5'));
        self::assertSame(ActionTokenRenewalStatus::NOT_ELIGIBLE, $this->service()->request('invalid', '203.0.113.5'));
        self::assertCount(1, $this->store->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testARateLimitedRequestIssuesAndMailsNothing(): void
    {
        $expired = $this->tokens->issue($this->binding(), $this->clock->now()->modify('+1 minute'));
        $this->clock->advance('+1 minute');

        self::assertSame(
            ActionTokenRenewalStatus::RATE_LIMITED,
            $this->service(allowed: false)->request($expired->token(), '203.0.113.5')
        );
        self::assertCount(1, $this->store->records);
        self::assertSame([], $this->mailer->sent);
    }

    public function testAMessageTheQueueRefusesIsADeliveryFailure(): void
    {
        $expired = $this->tokens->issue($this->binding(), $this->clock->now()->modify('+1 minute'));
        $this->clock->advance('+1 minute');
        $this->mailer->status = MailQueueStatus::SUPPRESSED;

        $this->expectException(ActionTokenDeliveryException::class);
        $this->service()->request($expired->token(), '203.0.113.5');
    }

    private function service(bool $allowed = true): ActionTokenRenewalService
    {
        return new ActionTokenRenewalService(
            $this->tokens,
            new ActionTokenRateLimiter(new RenewalServiceRateLimitStore($allowed), $this->clock, str_repeat('k', 32)),
            $this->mailer
        );
    }

    public function testASignInLinkIsNeverRenewedHere(): void
    {
        $login = new ActionTokenBinding(ActionTokenPurpose::LOGIN, 'user', 42, 'dean@example.test');
        $expired = $this->tokens->issue($login, $this->clock->now()->modify('+1 minute'));
        $this->clock->advance('+1 minute');

        self::assertSame(ActionTokenRenewalStatus::NOT_ELIGIBLE, $this->service()->request($expired->token(), '203.0.113.5'));
        self::assertSame([], $this->mailer->sent);
    }

    private function binding(): ActionTokenBinding
    {
        return new ActionTokenBinding(ActionTokenPurpose::CONFIRM, 'candidate', 17, 'events@example.test');
    }
}

final class RenewalServiceTokenStore extends ActionTokenStore
{
    public function __construct()
    {
    }

    /** @var array<string, ActionTokenRecord> */
    public array $records = [];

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

        if ($record === null || ! $record->binding->equals($binding) || $record->usedAt !== null || $record->expiresAt <= $now) {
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

final class RenewalServiceRateLimitStore extends ActionTokenRateLimitStore
{
    public function __construct(private bool $allowed = true)
    {
    }

    public function consume(string $scopeHash, DateTimeImmutable $windowStart, int $limit): bool
    {
        return $this->allowed;
    }
}

final class RenewalServiceMailer implements MailerInterface
{
    /** @var list<OutboundEmail> */
    public array $sent = [];
    public MailQueueStatus $status = MailQueueStatus::QUEUED;

    public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
    {
        $this->sent[] = $email;

        return new MailQueueEnqueueResult(count($this->sent), $this->status, false);
    }
}

final class RenewalServiceTestClock implements ClockInterface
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
