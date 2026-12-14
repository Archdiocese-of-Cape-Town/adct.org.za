<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Mail {

    require_once __DIR__ . '/../../../Support/MailQueueWordPressStubs.php';

    use ADCT\ParishIntake\Infra\Mail\EmailThreadHeaders;
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
    use ADCT\ParishIntake\Infra\Mail\MailPriority;
    use ADCT\ParishIntake\Infra\Mail\MailQueue;
    use ADCT\ParishIntake\Infra\Mail\MailQueueDispatchStatus;
    use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
    use ADCT\ParishIntake\Infra\Mail\MailQueueSenderJob;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStats;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
    use ADCT\ParishIntake\Infra\Mail\MailQueueWordPressFixture as WordPress;
    use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
    use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
    use DateTimeImmutable;
    use DomainException;
    use InvalidArgumentException;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class MailQueueTest extends TestCase
    {
        private DateTimeImmutable $start;
        private InMemoryMailQueueRepository $repository;
        private MailQueueTestClock $clock;

        protected function setUp(): void
        {
            WordPress::reset();
            $this->start = new DateTimeImmutable('2026-09-25T08:00:00+02:00');
            $this->repository = new InMemoryMailQueueRepository();
            $this->clock = new MailQueueTestClock($this->start);
        }

        public function testRejectsInvalidRecipientsAndHeaderInjection(): void
        {
            $this->expectException(InvalidArgumentException::class);

            new OutboundEmail(
                "person@example.test\r\nBcc: other@example.test",
                'Safe subject',
                '<p>Notice</p>',
                'Notice',
                MailPriority::APPROVER_OR_CHANGE
            );
        }

        public function testRejectsNewlinesInSubject(): void
        {
            $this->expectException(InvalidArgumentException::class);

            new OutboundEmail(
                'person@example.test',
                "Notice\r\nBcc: other@example.test",
                '<p>Notice</p>',
                'Notice',
                MailPriority::APPROVER_OR_CHANGE
            );
        }

        public function testHourlyCapDefaultsToOneHundredAndCannotExceedSharedHostLimit(): void
        {
            self::assertSame(100, $this->queue()->hourlyCap);
            self::assertSame(1, $this->queue(1)->hourlyCap);
            self::assertSame(500, $this->queue(500)->hourlyCap);

            $this->expectException(InvalidArgumentException::class);
            $this->queue(501);
        }

        public function testGroupKeyDeduplicatesIdenticalComposedMessageAndRejectsChangedContent(): void
        {
            $queue = $this->queue();
            $email = $this->email(
                'approver@example.test',
                MailPriority::APPROVER_OR_CHANGE,
                'approver:17:run:20260925:recipient:approver'
            );

            $first = $queue->enqueue($email);
            $duplicate = $queue->enqueue($email);

            self::assertFalse($first->duplicate);
            self::assertTrue($duplicate->duplicate);
            self::assertSame($first->id, $duplicate->id);
            self::assertSame(MailQueueStatus::QUEUED, $duplicate->status);

            $this->expectException(DomainException::class);
            $queue->enqueue(new OutboundEmail(
                $email->recipient,
                $email->subject,
                '<p>A different, distinct notice.</p>',
                'A different, distinct notice.',
                $email->priority,
                $email->groupKey
            ));
        }

        public function testThreadHeadersAndPayloadFingerprintArePartOfQueuePayloadEquality(): void
        {
            $email = $this->confirmation(EmailThreadHeaders::fromOriginalMessageId('<notice@example.test>'), 'a');

            self::assertTrue($email->hasSamePayload($email));
            self::assertFalse($email->hasSamePayload(
                $this->confirmation(EmailThreadHeaders::fromOriginalMessageId('<other@example.test>'), 'a')
            ));
            self::assertFalse($email->hasSamePayload(
                $this->confirmation(EmailThreadHeaders::fromOriginalMessageId('<notice@example.test>'), 'b')
            ));
        }

        public function testPriorityOneEnqueueRequestsBoundedImmediateDispatch(): void
        {
            $calls = 0;
            $queue = $this->queue(dispatchNow: static function () use (&$calls): void {
                ++$calls;
            });

            $queue->enqueue($this->email('login@example.test', MailPriority::LOGIN_OR_CONFIRMATION));
            $queue->enqueue($this->email('approver@example.test', MailPriority::APPROVER_OR_CHANGE));

            self::assertSame(1, $calls);
        }

        public function testSuppressedRecipientNeverReachesDeliveryOrConsumesHourlyCap(): void
        {
            $queue = $this->queue(1, TestModeSettings::fromValues('enabled', ['allowed@example.test']));

            $suppressed = $queue->enqueue($this->email(
                'blocked@example.test',
                MailPriority::LOGIN_OR_CONFIRMATION,
                'login:blocked:1'
            ));
            $queue->enqueue($this->email('allowed@example.test', MailPriority::REMINDER_OR_DIGEST, 'digest:allowed:1'));

            self::assertSame(MailQueueStatus::SUPPRESSED, $suppressed->status);
            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(['allowed@example.test'], WordPress::recipients());
            self::assertSame(1, $queue->stats()->sentInLastHour);
            self::assertSame(0, $queue->stats()->pendingCount);
        }

        public function testTestModeIsRecheckedBeforeAnAlreadyQueuedMessageIsDelivered(): void
        {
            $this->queue()->enqueue($this->email('blocked@example.test', MailPriority::APPROVER_OR_CHANGE));
            $later = $this->queue(1, TestModeSettings::fromValues('enabled', ['other@example.test']));

            self::assertSame(MailQueueDispatchStatus::SUPPRESSED, $later->dispatchOne());
            self::assertSame([], WordPress::$sent);
            self::assertSame(0, $later->stats()->sentInLastHour);
        }

        public function testWithoutFixedSettingsTheStoredTestModeIsReadForEachCheck(): void
        {
            $queue = new MailQueue($this->repository, $this->clock);
            $allowed = $queue->enqueue($this->email('queued@example.test', MailPriority::REMINDER_OR_DIGEST));

            WordPress::$options = [
                TestModeSettings::TEST_MODE_OPTION => TestModeSettings::MODE_ENABLED,
                TestModeSettings::ALLOWLIST_OPTION => ['allowed@example.test'],
            ];

            self::assertSame(MailQueueStatus::QUEUED, $allowed->status);
            self::assertSame(MailQueueDispatchStatus::SUPPRESSED, $queue->dispatchOne());
            self::assertSame(
                MailQueueStatus::SUPPRESSED,
                $queue->enqueue($this->email('other@example.test', MailPriority::REMINDER_OR_DIGEST))->status
            );
        }

        public function testPriorityOneLoginLinkGoesBeforeTwoHundredDigests(): void
        {
            $queue = $this->queue();

            for ($index = 1; $index <= 200; ++$index) {
                $queue->enqueue($this->email(sprintf('digest-%03d@example.test', $index), MailPriority::REMINDER_OR_DIGEST));
            }

            $queue->enqueue($this->email('login@example.test', MailPriority::LOGIN_OR_CONFIRMATION));

            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(['login@example.test'], WordPress::recipients());
        }

        public function testHourlyCapCountsSuccessfulSendsAcrossDispatchesAndRollingWindow(): void
        {
            $queue = $this->queue(2);

            foreach (['one', 'two', 'three'] as $name) {
                $queue->enqueue($this->email($name . '@example.test', MailPriority::REMINDER_OR_DIGEST));
            }

            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(MailQueueDispatchStatus::CAP_REACHED, $queue->dispatchOne());
            self::assertSame(2, $queue->stats()->sentInLastHour);

            $this->clock->advance(3599);
            self::assertSame(MailQueueDispatchStatus::CAP_REACHED, $queue->dispatchOne());

            $this->clock->advance(1);
            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(1, $queue->stats()->sentInLastHour);
        }

        public function testConcurrentClaimsReserveTheLastHourlySlotAtomically(): void
        {
            $first = $this->queueRow('first@example.test');
            $second = $this->queueRow('second@example.test');

            $firstClaim = $this->repository->claim($first, $this->clock->now(), 1, 3600);

            self::assertInstanceOf(MailQueueRecord::class, $firstClaim);
            self::assertSame(MailQueueStatus::SENDING, $firstClaim->status);
            self::assertSame(
                MailQueueDispatchStatus::CAP_REACHED,
                $this->repository->claim($second, $this->clock->now(), 1, 3600)
            );
        }

        public function testFailedDeliveryUsesExponentialBackoffAndStopsAfterFiveAttempts(): void
        {
            $queue = $this->queue();
            $enqueued = $queue->enqueue($this->email('retry@example.test', MailPriority::APPROVER_OR_CHANGE, 'retry:example:1'));
            WordPress::$result = false;
            $delays = [60, 120, 240, 480];

            for ($attempt = 1; $attempt <= MailQueue::MAX_ATTEMPTS; ++$attempt) {
                $result = $queue->dispatchOne();
                $record = $this->repository->records[$enqueued->id];

                if ($attempt < MailQueue::MAX_ATTEMPTS) {
                    self::assertSame(MailQueueDispatchStatus::RETRY_SCHEDULED, $result);
                    self::assertSame(MailQueueStatus::QUEUED, $record->status);
                    self::assertSame(
                        $this->clock->now()->getTimestamp() + $delays[$attempt - 1],
                        $record->nextAttemptAt?->getTimestamp()
                    );
                    self::assertSame(MailQueueDispatchStatus::EMPTY, $queue->dispatchOne());
                    $this->clock->advance($delays[$attempt - 1]);
                } else {
                    self::assertSame(MailQueueDispatchStatus::FAILED, $result);
                    self::assertSame(MailQueueStatus::FAILED, $record->status);
                    self::assertNull($record->nextAttemptAt);
                    self::assertSame('wp_mail_returned_false', $record->errorCode);
                }
            }

            self::assertCount(MailQueue::MAX_ATTEMPTS, WordPress::$sent);
            self::assertSame(0, $queue->stats()->sentInLastHour);
            self::assertSame(1, $queue->stats()->failedCount);
            self::assertSame(MailQueueDispatchStatus::EMPTY, $queue->dispatchOne());
        }

        public function testRetryDelayDoublesFromOneMinuteUpToSixHours(): void
        {
            self::assertSame(60, MailQueue::retryDelaySeconds(1));
            self::assertSame(480, MailQueue::retryDelaySeconds(4));
            self::assertSame(21600, MailQueue::retryDelaySeconds(40));

            $this->expectException(InvalidArgumentException::class);
            MailQueue::retryDelaySeconds(0);
        }

        public function testAThrowingTransportKeepsTheCapReservationUntilRecovery(): void
        {
            $queue = $this->queue(1);
            $unknown = $queue->enqueue($this->email('unknown@example.test', MailPriority::APPROVER_OR_CHANGE));
            $waiting = $queue->enqueue($this->email('waiting@example.test', MailPriority::REMINDER_OR_DIGEST));
            WordPress::$exception = new RuntimeException('SMTP may have accepted the message.');

            self::assertSame(MailQueueDispatchStatus::OUTCOME_UNKNOWN, $queue->dispatchOne());
            self::assertSame(MailQueueStatus::SENDING, $this->repository->records[$unknown->id]->status);
            self::assertSame(1, $this->repository->records[$unknown->id]->attempts);
            self::assertNull($this->repository->records[$unknown->id]->errorCode);
            self::assertSame(MailQueueStatus::QUEUED, $this->repository->records[$waiting->id]->status);
            self::assertSame([], WordPress::$hooks['phpmailer_init']);

            $this->clock->advance(3599);

            self::assertSame(MailQueueDispatchStatus::CAP_REACHED, $queue->dispatchOne());
            self::assertSame(MailQueueStatus::SENDING, $this->repository->records[$unknown->id]->status);
            self::assertSame(0, $queue->stats()->sentInLastHour);
            self::assertSame(0, $queue->stats()->failedCount);

            $this->clock->advance(1);

            self::assertSame(MailQueueDispatchStatus::INTERRUPTED_REQUEUED, $queue->dispatchOne());
            self::assertSame(MailQueueStatus::QUEUED, $this->repository->records[$unknown->id]->status);
            self::assertSame(
                $this->clock->now()->getTimestamp() + 60,
                $this->repository->records[$unknown->id]->nextAttemptAt?->getTimestamp()
            );
            self::assertCount(1, WordPress::$sent);
        }

        public function testInterruptedClaimRemainsReservedForAnHourThenRetries(): void
        {
            $queue = $this->queue(1);
            $enqueued = $queue->enqueue($this->email('crash@example.test', MailPriority::APPROVER_OR_CHANGE));
            $other = $this->queueRow('other@example.test', MailPriority::REMINDER_OR_DIGEST);

            self::assertInstanceOf(MailQueueRecord::class, $this->repository->claim($enqueued->id, $this->clock->now(), 1, 3600));
            self::assertSame(
                MailQueueDispatchStatus::CAP_REACHED,
                $this->repository->claim($other, $this->clock->now(), 1, 3600)
            );
            $this->repository->markSuppressed($this->repository->records[$other], $this->clock->now());

            $this->clock->advance(3599);
            self::assertSame(MailQueueDispatchStatus::EMPTY, $queue->dispatchOne());

            $this->clock->advance(1);
            self::assertSame(MailQueueDispatchStatus::INTERRUPTED_REQUEUED, $queue->dispatchOne());
            self::assertSame(MailQueueStatus::QUEUED, $this->repository->records[$enqueued->id]->status);
            self::assertSame(
                $this->clock->now()->getTimestamp() + 60,
                $this->repository->records[$enqueued->id]->nextAttemptAt?->getTimestamp()
            );

            $this->clock->advance(59);
            self::assertSame(MailQueueDispatchStatus::EMPTY, $queue->dispatchOne());
            $this->clock->advance(1);
            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame(['crash@example.test'], WordPress::recipients());
        }

        public function testStatsExposePendingCountAndAgeWithoutMessageContent(): void
        {
            $queue = $this->queue();
            $queue->enqueue($this->email('pending@example.test', MailPriority::REMINDER_OR_DIGEST));
            $this->clock->advance(120);

            $stats = $queue->stats();

            self::assertSame(1, $stats->pendingCount);
            self::assertSame(120, $stats->oldestPendingAgeSeconds);
            self::assertSame(0, $stats->sentInLastHour);
            self::assertSame(0, $stats->failedCount);
            self::assertObjectNotHasProperty('body_html', $stats);
        }

        public function testPruneRemovesSentRowsOlderThanThirtyDays(): void
        {
            $queue = $this->queue();
            $queue->enqueue($this->email('old@example.test', MailPriority::REMINDER_OR_DIGEST));
            $queue->dispatchOne();
            $this->clock->advance(30 * 86400 - 1);

            self::assertSame(0, $queue->pruneSent());

            $this->clock->advance(2);

            self::assertSame(1, $queue->pruneSent());
            self::assertSame([], $this->repository->records);
        }

        public function testDeliversHtmlWithTextAlternativeToOneRecipientAndNoAttachments(): void
        {
            $this->sendOne($this->email('parish@example.test', MailPriority::APPROVER_OR_CHANGE));

            self::assertSame([
                'to' => 'parish@example.test',
                'subject' => 'A fictional parish notice',
                'message' => '<p>This is an invented example.</p>',
                'headers' => ['Content-Type: text/html; charset=UTF-8'],
                'attachments' => [],
                'alt_body' => 'This is an invented example.',
                'message_id' => '',
            ], WordPress::$sent[0]);
            self::assertSame([], WordPress::$hooks['phpmailer_init']);
        }

        public function testDeliveryUsesTheStoredMessageId(): void
        {
            $queue = $this->queue();
            $queued = $queue->enqueue($this->email('parish@example.test', MailPriority::APPROVER_OR_CHANGE));
            $record = $this->repository->records[$queued->id];
            $this->repository->records[$queued->id] = new MailQueueRecord(
                $record->id,
                $record->email,
                $record->status,
                $record->attempts,
                $record->createdAt,
                $record->updatedAt,
                messageId: '<adct-pi.abc123@example.test>'
            );

            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertSame('<adct-pi.abc123@example.test>', WordPress::$sent[0]['message_id']);
            self::assertSame([], WordPress::$hooks['phpmailer_init']);
            self::assertSame('', WordPress::$mailer?->MessageID, 'The shared mailer must not hand our Message-ID to the next email.');
        }

        public function testTextOnlyEmailUsesPlainTextContentType(): void
        {
            $this->sendOne(new OutboundEmail('parish@example.test', 'A notice', '', 'Plain-text notice', MailPriority::APPROVER_OR_CHANGE));

            self::assertSame('Plain-text notice', WordPress::$sent[0]['message']);
            self::assertSame(['Content-Type: text/plain; charset=UTF-8'], WordPress::$sent[0]['headers']);
            self::assertSame('', WordPress::$sent[0]['alt_body']);
        }

        public function testDeliveryAddsValidatedThreadHeaders(): void
        {
            $this->sendOne(new OutboundEmail(
                'parish@example.test',
                'A fictional notice',
                '<p>HTML notice</p>',
                'Plain-text notice',
                MailPriority::APPROVER_OR_CHANGE,
                null,
                EmailThreadHeaders::fromOriginalMessageId('<inbound@example.test>')
            ));

            self::assertSame([
                'Content-Type: text/html; charset=UTF-8',
                'In-Reply-To: <inbound@example.test>',
                'References: <inbound@example.test>',
            ], WordPress::$sent[0]['headers']);
        }

        public function testTheSenderJobSendsOneEmailPerStepAndStopsWhenTheQueueIsEmpty(): void
        {
            $queue = $this->queue();
            $queue->enqueue($this->email('one@example.test', MailPriority::APPROVER_OR_CHANGE));
            $queue->enqueue($this->email('two@example.test', MailPriority::APPROVER_OR_CHANGE));
            $job = new MailQueueSenderJob($queue);

            $job->beginRun();
            self::assertInstanceOf(JobStepResult::class, $job->processNext(null));
            self::assertInstanceOf(JobStepResult::class, $job->processNext(null));
            self::assertNull($job->processNext(null));
            self::assertSame(['one@example.test', 'two@example.test'], WordPress::recipients());
            self::assertSame('send_mail', $job->id());
        }

        private function sendOne(OutboundEmail $email): void
        {
            $queue = $this->queue();
            $queue->enqueue($email);

            self::assertSame(MailQueueDispatchStatus::SENT, $queue->dispatchOne());
            self::assertCount(1, WordPress::$sent);
        }

        private function queue(
            int $hourlyCap = 100,
            ?TestModeSettings $testMode = null,
            ?\Closure $dispatchNow = null
        ): MailQueue {
            return new MailQueue(
                $this->repository,
                $this->clock,
                $hourlyCap,
                $testMode ?? TestModeSettings::fromValues('disabled', []),
                $dispatchNow
            );
        }

        private function queueRow(string $recipient, MailPriority $priority = MailPriority::APPROVER_OR_CHANGE): int
        {
            return $this->repository->enqueue(
                $this->email($recipient, $priority),
                MailQueueStatus::QUEUED,
                $this->clock->now()
            )->id;
        }

        private function confirmation(?EmailThreadHeaders $threadHeaders, string $fingerprintCharacter): OutboundEmail
        {
            return new OutboundEmail(
                'sender@example.test',
                'Confirmation preview',
                '<p>Preview</p>',
                'Preview',
                MailPriority::LOGIN_OR_CONFIRMATION,
                'confirmation:901',
                $threadHeaders,
                str_repeat($fingerprintCharacter, 64)
            );
        }

        private function email(string $recipient, MailPriority $priority, ?string $groupKey = null): OutboundEmail
        {
            return new OutboundEmail(
                $recipient,
                'A fictional parish notice',
                '<p>This is an invented example.</p>',
                'This is an invented example.',
                $priority,
                $groupKey
            );
        }
    }

    final class MailQueueTestClock implements ClockInterface
    {
        public function __construct(private DateTimeImmutable $currentTime)
        {
        }

        public function now(): DateTimeImmutable
        {
            return $this->currentTime;
        }

        public function advance(int $seconds): void
        {
            $this->currentTime = $this->currentTime->modify('+' . $seconds . ' seconds');
        }
    }

    final class InMemoryMailQueueRepository extends MailQueueRepository
    {
        public function __construct()
        {
        }

        /**
         * @var array<int, MailQueueRecord>
         */
        public array $records = [];

        private int $nextId = 1;

        public function enqueue(
            OutboundEmail $email,
            MailQueueStatus $initialStatus,
            DateTimeImmutable $now
        ): MailQueueEnqueueResult {
            if ($email->groupKey !== null) {
                foreach ($this->records as $existing) {
                    if (
                        $existing->email->recipient === $email->recipient
                        && $existing->email->groupKey === $email->groupKey
                    ) {
                        if (! $existing->email->hasSamePayload($email)) {
                            throw new DomainException('Different composed content uses this group key.');
                        }

                        return new MailQueueEnqueueResult($existing->id, $existing->status, true);
                    }
                }
            }

            $id = $this->nextId++;
            $this->records[$id] = new MailQueueRecord(
                $id,
                $email,
                $initialStatus,
                0,
                $now,
                $now,
                null,
                null,
                $initialStatus === MailQueueStatus::SUPPRESSED ? 'recipient_not_allowlisted' : null
            );

            return new MailQueueEnqueueResult($id, $initialStatus, false);
        }

        public function findByRecipientAndGroupKey(string $recipient, string $groupKey): ?MailQueueRecord
        {
            foreach ($this->records as $record) {
                if (
                    $record->email->recipient === strtolower(trim($recipient))
                    && $record->email->groupKey === $groupKey
                ) {
                    return $record;
                }
            }

            return null;
        }

        public function findAllByGroupKey(string $groupKey): array
        {
            return array_slice(array_values(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->email->groupKey === $groupKey
            )), 0, 2);
        }

        public function findNextDue(DateTimeImmutable $now): ?MailQueueRecord
        {
            $queued = array_values(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->status === MailQueueStatus::QUEUED
                    && ($record->nextAttemptAt === null || $record->nextAttemptAt <= $now)
            ));
            usort($queued, static function (MailQueueRecord $first, MailQueueRecord $second): int {
                return ($first->email->priority->value <=> $second->email->priority->value)
                    ?: ($first->createdAt->getTimestamp() <=> $second->createdAt->getTimestamp())
                    ?: ($first->id <=> $second->id);
            });

            return $queued[0] ?? null;
        }

        public function findExpiredClaim(DateTimeImmutable $cutoff): ?MailQueueRecord
        {
            $expired = array_values(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->status === MailQueueStatus::SENDING
                    && $record->updatedAt <= $cutoff
            ));
            usort($expired, static fn (MailQueueRecord $first, MailQueueRecord $second): int =>
                ($first->updatedAt->getTimestamp() <=> $second->updatedAt->getTimestamp())
                ?: ($first->id <=> $second->id)
            );

            return $expired[0] ?? null;
        }

        public function claim(
            int $id,
            DateTimeImmutable $now,
            int $hourlyCap,
            int $windowSeconds
        ): MailQueueRecord|MailQueueDispatchStatus {
            $record = $this->records[$id] ?? null;

            if (
                $record === null
                || $record->status !== MailQueueStatus::QUEUED
                || ($record->nextAttemptAt !== null && $record->nextAttemptAt > $now)
            ) {
                return MailQueueDispatchStatus::CLAIM_LOST;
            }

            $cutoff = $now->modify('-' . $windowSeconds . ' seconds');
            $usage = count(array_filter(
                $this->records,
                static fn (MailQueueRecord $candidate): bool =>
                    ($candidate->status === MailQueueStatus::SENT
                        && $candidate->sentAt !== null
                        && $candidate->sentAt > $cutoff)
                    || ($candidate->status === MailQueueStatus::SENDING && $candidate->updatedAt > $cutoff)
            ));

            if ($usage >= $hourlyCap) {
                return MailQueueDispatchStatus::CAP_REACHED;
            }

            $claimed = $record->claimed($now);
            $this->records[$id] = $claimed;

            return $claimed;
        }

        public function markSent(MailQueueRecord $claim, DateTimeImmutable $sentAt): bool
        {
            if (! $this->isCurrentClaim($claim)) {
                return false;
            }

            $this->records[$claim->id] = new MailQueueRecord(
                $claim->id,
                $claim->email,
                MailQueueStatus::SENT,
                $claim->attempts,
                $claim->createdAt,
                $sentAt,
                null,
                $sentAt
            );

            return true;
        }

        public function markDeliveryFailure(
            MailQueueRecord $claim,
            DateTimeImmutable $failedAt,
            ?DateTimeImmutable $retryAt,
            string $errorCode
        ): bool {
            if (! $this->isCurrentClaim($claim)) {
                return false;
            }

            $this->records[$claim->id] = new MailQueueRecord(
                $claim->id,
                $claim->email,
                $retryAt === null ? MailQueueStatus::FAILED : MailQueueStatus::QUEUED,
                $claim->attempts,
                $claim->createdAt,
                $failedAt,
                $retryAt,
                null,
                $errorCode
            );

            return true;
        }

        public function markSuppressed(MailQueueRecord $queued, DateTimeImmutable $suppressedAt): bool
        {
            $current = $this->records[$queued->id] ?? null;

            if (
                $current === null
                || $current->status !== MailQueueStatus::QUEUED
                || $current->attempts !== $queued->attempts
                || $current->updatedAt != $queued->updatedAt
            ) {
                return false;
            }

            $this->records[$queued->id] = new MailQueueRecord(
                $queued->id,
                $queued->email,
                MailQueueStatus::SUPPRESSED,
                $queued->attempts,
                $queued->createdAt,
                $suppressedAt,
                null,
                null,
                'recipient_not_allowlisted'
            );

            return true;
        }

        public function markInterrupted(
            MailQueueRecord $claim,
            DateTimeImmutable $recoveredAt,
            ?DateTimeImmutable $retryAt
        ): bool {
            if (! $this->isCurrentClaim($claim)) {
                return false;
            }

            $this->records[$claim->id] = new MailQueueRecord(
                $claim->id,
                $claim->email,
                $retryAt === null ? MailQueueStatus::FAILED : MailQueueStatus::QUEUED,
                $claim->attempts,
                $claim->createdAt,
                $recoveredAt,
                $retryAt,
                null,
                'delivery_outcome_unknown_after_interruption'
            );

            return true;
        }

        public function stats(DateTimeImmutable $now, int $windowSeconds): MailQueueStats
        {
            $pending = array_values(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->status->isPending()
            ));
            $oldest = null;

            foreach ($pending as $record) {
                if ($oldest === null || $record->createdAt < $oldest) {
                    $oldest = $record->createdAt;
                }
            }

            $cutoff = $now->modify('-' . $windowSeconds . ' seconds');
            $sentCount = count(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->status === MailQueueStatus::SENT
                    && $record->sentAt !== null
                    && $record->sentAt > $cutoff
            ));
            $failedCount = count(array_filter(
                $this->records,
                static fn (MailQueueRecord $record): bool => $record->status === MailQueueStatus::FAILED
            ));

            return new MailQueueStats(
                count($pending),
                $oldest === null ? null : max(0, $now->getTimestamp() - $oldest->getTimestamp()),
                $sentCount,
                $failedCount
            );
        }

        public function pruneSentBefore(DateTimeImmutable $cutoff, int $limit): int
        {
            $removed = 0;

            foreach ($this->records as $id => $record) {
                if (
                    $record->status === MailQueueStatus::SENT
                    && $record->sentAt !== null
                    && $record->sentAt < $cutoff
                ) {
                    unset($this->records[$id]);
                    ++$removed;

                    if ($removed >= $limit) {
                        break;
                    }
                }
            }

            return $removed;
        }

        private function isCurrentClaim(MailQueueRecord $claim): bool
        {
            $current = $this->records[$claim->id] ?? null;

            return $current !== null
                && $current->status === MailQueueStatus::SENDING
                && $current->attempts === $claim->attempts
                && $current->updatedAt == $claim->updatedAt;
        }
    }
}
