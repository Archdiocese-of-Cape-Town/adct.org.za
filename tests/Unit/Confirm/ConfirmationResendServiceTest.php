<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ConfirmationOutcome;
use ADCT\ParishIntake\Confirm\ConfirmationResendService;
use ADCT\ParishIntake\Confirm\ResendCooldown;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepositoryInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** #176: a reviewer's resend, rendered from the current fields, under a fresh key, behind the booking's cooldown. */
final class ConfirmationResendServiceTest extends TestCase
{
    private MemoryTokenStore $tokens;
    private QueueingMailer $mailer;
    private FakeConfirmations $confirmations;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->tokens = new MemoryTokenStore();
        $this->mailer = new QueueingMailer();
        $this->confirmations = new FakeConfirmations();
        $this->clock = ConfirmDoubles::clock('2026-10-12 09:15:00');
    }

    public function testQueuesOneThreadedEmailFromTheClaimedBatchThroughTheQueue(): void
    {
        $result = $this->service()->resend(101, 7, 'reviewer@example.test', true);

        self::assertSame([ConfirmationOutcome::QUEUED, 'parish@example.test', 17], [$result->outcome, $result->recipient, $result->queueId]);
        self::assertSame(['2026-10-12 09:15:00', '2026-10-12 10:15:00'], [$result->sentAt->format('Y-m-d H:i:s'), $result->nextAllowedAt->format('Y-m-d H:i:s')]);
        self::assertCount(1, $this->mailer->emails);
        $email = $this->mailer->emails[0];
        self::assertStringContainsString('Harvest lunch', $email->htmlBody);
        self::assertSame(MailPriority::LOGIN_OR_CONFIRMATION, $email->priority);
        self::assertSame('confirmation-resend:101:20261012091500', $email->groupKey);
        self::assertNotNull($email->payloadFingerprint);
        self::assertSame(['In-Reply-To: <original-901@example.test>', 'References: <original-901@example.test>'], $email->threadHeaders?->toHeaderLines());
        self::assertSame([[101, 7, 'reviewer@example.test', true, 3600]], $this->confirmations->claims);
    }

    public function testAMessageWithNoUsableMessageIdIsStillResentJustUnthreaded(): void
    {
        $this->confirmations->resendBatch = ConfirmDoubles::batch(senderEmail: 'parish@example.test', originalMessageId: 'not-a-message-id');

        self::assertSame(ConfirmationOutcome::QUEUED, $this->service()->resend(101, 7, 'reviewer@example.test', true)->outcome);
        self::assertNull($this->mailer->emails[0]->threadHeaders);
    }

    public function testEveryPressGetsAFreshGroupKeyAndFreshBoundExpiringTokens(): void
    {
        $service = $this->service();
        $service->resend(101, 7, 'reviewer@example.test', true);
        $first = array_keys($this->tokens->records);
        $this->clock->current = $this->clock->current->modify('+1 second');
        $service->resend(101, 7, 'reviewer@example.test', true);
        $second = array_slice(array_keys($this->tokens->records), count($first));

        self::assertNotSame($this->mailer->emails[0]->groupKey, $this->mailer->emails[1]->groupKey);
        self::assertSame([4, 4, []], [count($first), count($second), array_intersect($first, $second)]);
        foreach ($this->tokens->records as $record) {
            self::assertSame('parish@example.test', $record->binding->email);
            self::assertGreaterThan($record->createdAt, $record->expiresAt);
            self::assertNull($record->usedAt);
        }
        $purposes = array_map(static fn ($record): ActionTokenPurpose => $record->binding->purpose, array_values($this->tokens->records));
        self::assertEqualsCanonicalizing([ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY, ActionTokenPurpose::EDIT], array_values(array_unique($purposes, SORT_REGULAR)));
    }

    public function testARefusedOrCooledDownBookingQueuesNothingAndIssuesNoTokens(): void
    {
        $this->confirmations->refuseWith = new DomainException('This event has no saved details to send yet.');
        try {
            $this->service()->resend(101, 7, 'dean@example.test', false);
            self::fail('A refused booking produced a resend.');
        } catch (DomainException $refusal) {
            self::assertSame('This event has no saved details to send yet.', $refusal->getMessage());
        }

        $zone = new DateTimeZone(ConfirmDoubles::ZONE);
        $this->confirmations->refuseWith = new ResendCooldown(new DateTimeImmutable('2026-10-12 09:00', $zone), new DateTimeImmutable('2026-10-12 10:00', $zone), 101);
        try {
            $this->service()->resend(101, 7, 'dean@example.test', false);
            self::fail('The cooldown did not refuse the resend.');
        } catch (ResendCooldown $refusal) {
            self::assertSame(['09:00', '10:00'], [$refusal->lastResentAt->format('H:i'), $refusal->retryAfter->format('H:i')]);
        }

        self::assertSame([[], []], [$this->mailer->emails, $this->tokens->records]);
        self::assertCount(2, $this->confirmations->claims, 'The booking is asked on every press; the service keeps no answer.');
        self::assertSame(3600, ConfirmationResendService::COOLDOWN_SECONDS);
    }

    public function testABatchWithNothingToSendOrNoSafeRecipientIsRefused(): void
    {
        foreach ([ConfirmDoubles::batch([], senderEmail: 'parish@example.test'), ConfirmDoubles::batch(senderEmail: 'no-reply@example.test')] as $batch) {
            $this->confirmations->resendBatch = $batch;
            try {
                $this->service()->resend(101, 7, 'reviewer@example.test', true);
                self::fail('An unsendable resend was queued.');
            } catch (DomainException) {
            }
        }
        self::assertSame([], $this->mailer->emails);
    }

    public function testTheOutcomeMirrorsTheStoredQueueRowAndAnUnverifiedRowFails(): void
    {
        foreach ([MailQueueStatus::SENT, MailQueueStatus::SUPPRESSED, MailQueueStatus::FAILED] as $status) {
            $this->mailer = new QueueingMailer($status);
            self::assertSame(ConfirmationOutcome::fromQueueStatus($status), $this->service()->resend(101, 7, 'reviewer@example.test', true)->outcome);
        }

        $this->mailer = new QueueingMailer();
        $this->mailer->store = false;
        $this->expectException(RuntimeException::class);
        $this->service()->resend(101, 7, 'reviewer@example.test', true);
    }

    public function testTheScreenReadsTheLastResendAndTheInjectedClock(): void
    {
        $this->confirmations->history = new DateTimeImmutable('2026-10-12 08:00:00');
        $service = $this->service();

        self::assertSame($this->confirmations->history, $service->lastResentAt(101));
        self::assertSame('2026-10-12 09:15:00', $service->now()->format('Y-m-d H:i:s'));
    }

    private function service(): ConfirmationResendService
    {
        $queue = $this->createStub(MailQueueRepositoryInterface::class);
        $queue->method('findByRecipientAndGroupKey')->willReturnCallback(fn (string $recipient, string $key) => $this->mailer->byRecipientAndGroupKey($recipient, $key));

        return new ConfirmationResendService($this->clock, $this->mailer, ConfirmDoubles::composer($this->tokens, $this->clock), $queue, $this->confirmations);
    }
}
