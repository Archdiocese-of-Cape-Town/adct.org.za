<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ConfirmationBatch;
use ADCT\ParishIntake\Confirm\ConfirmationOutcome;
use ADCT\ParishIntake\Confirm\ConfirmationPreviewJob;
use ADCT\ParishIntake\Confirm\ConfirmationReason;
use ADCT\ParishIntake\Confirm\ConfirmationRepository;
use ADCT\ParishIntake\Confirm\ConfirmationResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepositoryInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** One confirmation per inbound message, idempotent on `confirmation:<message>`. */
final class ConfirmationPreviewJobTest extends TestCase
{
    private MemoryTokenStore $tokens;
    private QueueingMailer $mailer;

    protected function setUp(): void
    {
        $this->tokens = new MemoryTokenStore();
        $this->mailer = new QueueingMailer();
    }

    public function testQueuesOneEmailWithEveryCandidateAndDistinctBoundActionTokens(): void
    {
        $result = $this->job()->enqueuePreview(ConfirmDoubles::batch([
            ConfirmDoubles::candidate(101, 'Harvest lunch'),
            ConfirmDoubles::candidate(102, 'Evening prayer'),
        ]));

        self::assertEquals(new ConfirmationResult(ConfirmationOutcome::QUEUED, null, 17), $result);
        self::assertCount(1, $this->mailer->emails);
        $email = $this->mailer->emails[0];
        self::assertStringContainsString('Harvest lunch', $email->htmlBody);
        self::assertStringContainsString('Evening prayer', $email->htmlBody);
        self::assertSame('confirmation:901', $email->groupKey);
        self::assertSame(MailPriority::LOGIN_OR_CONFIRMATION, $email->priority);
        self::assertSame(['In-Reply-To: <original-901@example.test>', 'References: <original-901@example.test>'], $email->threadHeaders?->toHeaderLines());
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/D', (string) $email->payloadFingerprint);
        $expected = [];
        foreach ([101, 102] as $id) {
            foreach (['confirm', 'deny', 'edit'] as $purpose) {
                $expected[] = $purpose . '|event_candidate|' . $id . '|sender@example.test';
            }
        }
        $expected[] = 'confirm|inbound_message|901|sender@example.test';
        self::assertSame($expected, $this->tokens->bindings());
        preg_match_all('/token=([A-Za-z0-9_-]+)/', $email->textBody, $links);
        self::assertCount(7, array_unique($links[1]), 'Every link carries its own token.');
    }

    public function testReportsThePersistedQueueStatus(): void
    {
        foreach ([
            [MailQueueStatus::SENT, ConfirmationOutcome::SENT, null],
            [MailQueueStatus::SENDING, ConfirmationOutcome::QUEUED, null],
            [MailQueueStatus::SUPPRESSED, ConfirmationOutcome::SUPPRESSED, ConfirmationReason::TEST_MODE],
            [MailQueueStatus::FAILED, ConfirmationOutcome::FAILED, ConfirmationReason::DELIVERY_FAILED],
        ] as [$status, $outcome, $reason]) {
            $this->mailer = new QueueingMailer($status);
            self::assertEquals(new ConfirmationResult($outcome, $reason, 17), $this->job()->enqueuePreview(ConfirmDoubles::batch()));
        }
    }

    public function testARetryFindsTheQueuedEmailInsteadOfSendingAnother(): void
    {
        $job = $this->job();
        $first = $job->enqueuePreview(ConfirmDoubles::batch());
        $tokens = count($this->tokens->records);

        self::assertEquals($first, $job->enqueuePreview(ConfirmDoubles::batch()));
        self::assertCount(1, $this->mailer->emails);
        self::assertCount($tokens, $this->tokens->records, 'No new tokens for a retry.');
    }

    /** A message retried after its outcome failed to record, under rules that have since changed. */
    #[DataProvider('changedRetries')]
    public function testAnEmailAlreadyQueuedWinsOverLaterRules(ConfirmationBatch $retry, ConfirmationResult $expected): void
    {
        $repository = new FakeConfirmations([
            ConfirmDoubles::batch(replyToEmail: 'parish-contact@example.test', replyToTrust: SenderTrust::VERIFIED),
            $retry,
        ], true);
        $job = $this->job($repository);

        try {
            $job->processNext(null);
            self::fail('The first outcome write should fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('Simulated inbound marker write failure.', $failure->getMessage());
        }
        self::assertNotNull($job->processNext(null));

        self::assertEquals([901 => $expected], $repository->recorded);
        self::assertCount(1, $this->mailer->emails);
        self::assertSame('parish-contact@example.test', $this->mailer->emails[0]->recipient);
        self::assertCount(4, $this->tokens->records);
    }

    /** @return iterable<string, array{ConfirmationBatch, ConfirmationResult}> */
    public static function changedRetries(): iterable
    {
        $verified = ['replyToEmail' => 'parish-contact@example.test', 'replyToTrust' => SenderTrust::VERIFIED];
        $queued = new ConfirmationResult(ConfirmationOutcome::QUEUED, null, 17);
        yield 'sender since blocked' => [ConfirmDoubles::batch(...$verified, senderTrust: SenderTrust::BLOCKED), $queued];
        yield 'now seen as automated' => [ConfirmDoubles::batch(...$verified, automatedOrList: true), $queued];
        yield 'reply-to no longer verified' => [
            ConfirmDoubles::batch(replyToEmail: 'parish-contact@example.test'),
            new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::QUEUE_CONFLICT),
        ];
        yield 'candidate since changed' => [
            ConfirmDoubles::batch([ConfirmDoubles::candidate(101, 'Changed title')], ...$verified),
            new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::QUEUE_CONFLICT),
        ];
    }

    public function testAQueuedRowWithoutAFingerprintOrTwoRowsForOneKeyAreConflicts(): void
    {
        $now = new DateTimeImmutable('2026-10-01 12:00:00');
        $row = new MailQueueRecord(18, new OutboundEmail(
            'sender@example.test',
            'Existing preview',
            '<p>Existing preview</p>',
            'Existing preview',
            MailPriority::LOGIN_OR_CONFIRMATION,
            'confirmation:901'
        ), MailQueueStatus::QUEUED, 0, $now, $now);
        $conflict = new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::QUEUE_CONFLICT);

        $this->mailer->rows = [$row];
        self::assertEquals($conflict, $this->job()->enqueuePreview(ConfirmDoubles::batch()));
        $this->mailer->rows = [$row, $row];
        self::assertEquals($conflict, $this->job()->enqueuePreview(ConfirmDoubles::batch()));
        self::assertSame([], $this->mailer->emails);
    }

    #[DataProvider('suppressed')]
    public function testSuppressesBeforeIssuingTokensOrQueueing(ConfirmationBatch $batch, ConfirmationReason $reason): void
    {
        self::assertEquals(
            new ConfirmationResult(ConfirmationOutcome::SUPPRESSED, $reason),
            $this->job()->enqueuePreview($batch)
        );
        self::assertSame([], $this->mailer->emails);
        self::assertSame([], $this->tokens->records);
    }

    /** @return iterable<string, array{ConfirmationBatch, ConfirmationReason}> */
    public static function suppressed(): iterable
    {
        yield 'only repeats' => [ConfirmDoubles::batch([], emptyReason: ConfirmationReason::DUPLICATE), ConfirmationReason::DUPLICATE];
        yield 'no candidates' => [ConfirmDoubles::batch([]), ConfirmationReason::NO_CANDIDATES];
        yield 'blocked sender, even with a verified reply-to' => [
            ConfirmDoubles::batch(senderTrust: SenderTrust::BLOCKED, replyToEmail: 'parish-contact@example.test', replyToTrust: SenderTrust::VERIFIED),
            ConfirmationReason::BLOCKED_SENDER,
        ];
        yield 'automated or list mail' => [ConfirmDoubles::batch(automatedOrList: true), ConfirmationReason::AUTOMATED_OR_LIST];
        foreach (['no-reply@example.test', 'do-not-reply@example.test', 'not-an-email', null] as $sender) {
            yield 'unsafe sender ' . var_export($sender, true) => [ConfirmDoubles::batch(senderEmail: $sender), ConfirmationReason::NO_SAFE_RECIPIENT];
        }
    }

    #[DataProvider('recipients')]
    public function testOnlyAVerifiedSafeReplyToReplacesTheSender(?string $replyTo, string $trust, string $recipient): void
    {
        $this->job()->enqueuePreview(ConfirmDoubles::batch(replyToEmail: $replyTo, replyToTrust: $trust));

        self::assertSame($recipient, $this->mailer->emails[0]->recipient);
        foreach ($this->tokens->records as $record) {
            self::assertSame($recipient, $record->binding->email, 'Every link is bound to the recipient.');
        }
    }

    /** @return iterable<string, array{?string, string, string}> */
    public static function recipients(): iterable
    {
        yield 'verified reply-to' => ['Parish-Contact@example.test', SenderTrust::VERIFIED, 'parish-contact@example.test'];
        yield 'unverified reply-to' => ['unverified@example.test', SenderTrust::UNKNOWN, 'sender@example.test'];
        yield 'blocked reply-to' => ['blocked@example.test', SenderTrust::BLOCKED, 'sender@example.test'];
        yield 'verified no-reply reply-to' => ['no-reply@example.test', SenderTrust::VERIFIED, 'sender@example.test'];
        yield 'no reply-to' => [null, SenderTrust::UNKNOWN, 'sender@example.test'];
    }

    public function testAFailedEnqueueIsRecoveredOnlyWhenAnotherWorkerQueuedTheSameEmail(): void
    {
        $this->mailer->failWith = new RuntimeException('Duplicate key.');
        self::assertSame(ConfirmationOutcome::QUEUED, $this->job()->enqueuePreview(ConfirmDoubles::batch())->outcome);

        $this->mailer = new QueueingMailer();
        $this->mailer->failWith = new RuntimeException('Database gone.');
        $this->mailer->store = false;
        $this->expectExceptionMessage('Database gone.');
        $this->job()->enqueuePreview(ConfirmDoubles::batch());
    }

    public function testRecordsEachMessageAndAnUnreadableOneDoesNotStarveTheRest(): void
    {
        $repository = new FakeConfirmations([
            ConfirmDoubles::batch([], 900, emptyReason: ConfirmationReason::RAW_MESSAGE_UNAVAILABLE),
            ConfirmDoubles::batch([], 901, emptyReason: ConfirmationReason::DUPLICATE),
            ConfirmDoubles::batch(messageId: 902, senderTrust: SenderTrust::BLOCKED),
        ]);
        $job = $this->job($repository);

        self::assertNotNull($job->processNext(null));
        self::assertNotNull($job->processNext(null));
        self::assertNotNull($job->processNext(null));
        self::assertNull($job->processNext(null));
        self::assertEquals([
            900 => new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::RAW_MESSAGE_UNAVAILABLE),
            901 => new ConfirmationResult(ConfirmationOutcome::SUPPRESSED, ConfirmationReason::DUPLICATE),
            902 => new ConfirmationResult(ConfirmationOutcome::SUPPRESSED, ConfirmationReason::BLOCKED_SENDER),
        ], $repository->recorded);
    }

    private function job(?ConfirmationRepository $repository = null): ConfirmationPreviewJob
    {
        $queue = $this->createMock(MailQueueRepositoryInterface::class);
        $queue->method('findAllByGroupKey')->willReturnCallback(fn (string $key): array => $this->mailer->byGroupKey($key));

        return new ConfirmationPreviewJob(
            $repository ?? new FakeConfirmations([]),
            ConfirmDoubles::composer($this->tokens),
            $this->mailer,
            $queue,
            ConfirmDoubles::clock('2026-10-01 12:30:00')
        );
    }
}
