<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake;

use ADCT\ParishIntake\Confirm\ReplyWithChanges;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Directory\ContactService;
use ADCT\ParishIntake\Directory\ParishActivity;
use ADCT\ParishIntake\Core\Directory\DirectorySnapshot;
use ADCT\ParishIntake\Directory\SenderLearningService;
use ADCT\ParishIntake\Core\Directory\SenderParishSuggester;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ingestion\MimeMessageParser;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionLimits;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Parsing\ParseOutcome;
use ADCT\ParishIntake\Core\Parsing\Ai\AiTimeBudget;
use ADCT\ParishIntake\Core\Parsing\Pipeline;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Ports\DirectorySnapshotProviderInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\InboundMessageProcessingFailure;
use ADCT\ParishIntake\Intake\InboundMessageProcessingJob;
use ADCT\ParishIntake\Intake\InboundMessageProcessingRecord;
use ADCT\ParishIntake\Intake\InboundMessageStore;
use ADCT\ParishIntake\Intake\Ocr\ImageExtractionStore;
use ADCT\ParishIntake\Intake\Ocr\OcrSpaceProvider;
use ADCT\ParishIntake\Intake\Ocr\OcrTextEnrichmentService;
use ADCT\ParishIntake\Intake\Ocr\StoredImageAttachment;
use ADCT\ParishIntake\Intake\Pdf\AttachmentExtractionStore;
use ADCT\ParishIntake\Intake\Pdf\PdfTextEnrichmentService;
use ADCT\ParishIntake\Intake\Pdf\PrinsFrankPdfTextExtractor;
use ADCT\ParishIntake\Intake\Pdf\StoredPdfAttachment;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class InboundMessageProcessingJobTest extends TestCase
{
    private const MESSAGE_ID = 41;

    public function testTheDefaultFailureLogRecordsOnlyDiagnosticMetadata(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'adct-pi-log');
        $previous = ini_set('error_log', (string) $log);

        try {
            InboundMessageProcessingJob::logToErrorLog(41, 'pipeline_parse', RuntimeException::class);
            $written = (string) file_get_contents((string) $log);
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink((string) $log);
        }

        self::assertStringEndsWith(
            '[ADCT Parish Intake] Inbound message processing failed (message_id=41 context=pipeline_parse exception=RuntimeException).'
            . PHP_EOL,
            $written
        );
    }

    #[DataProvider('missedEventCases')]
    public function testSkippedEventWarningSurvivesIntakeWithoutInventingCandidates(bool $mixed, bool $list = false): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message(isAutoReply: $list));
        $raw = file_get_contents(__DIR__ . '/../../fixtures/emails/unheaded-event-after-intentions.eml');
        self::assertIsString($raw);
        if ($list) {
            $raw = "List-Id: Fictional parish notices <notices.example.test>\r\nPrecedence: list\r\n" . $raw;
        }
        if ($mixed) {
            $raw .= "\n\nCOMMUNITY EVENTS\nPlease join the community supper on 12 October 2026 at 18:30 at Example Hall.\n";
        }
        $fixture['storage']->files['private-message.eml'] = $raw;

        $fixture['job']->processNext(null);

        self::assertSame($list && ! $mixed ? 'ignored' : 'parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        $expectedNote = ($list && ! $mixed
            ? 'This automated or mailing-list message did not contain an event to review. '
            : '') . 'Parser warning: 1 possible event notice(s) may have been missed after a private section. '
            . 'Check the original email; skipped text is not shown.';
        self::assertSame($expectedNote, $fixture['messages']->errors[self::MESSAGE_ID]);
        self::assertLessThanOrEqual(65535, strlen($expectedNote));
        self::assertCount($mixed ? 1 : 0, $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
        self::assertStringNotContainsString(
            'Fictional Person Alpha',
            json_encode($fixture['candidates']->candidates, JSON_THROW_ON_ERROR)
                . $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame([], $fixture['failureLogger']->failures);
        self::assertStringNotContainsString('Parish braai', $fixture['messages']->errors[self::MESSAGE_ID]);

        // An interrupted retry refreshes the warning without duplicating drafts.
        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->startedAt[self::MESSAGE_ID] = null; // an abandoned claim
        $fixture['job']->processNext(null);
        self::assertCount($mixed ? 1 : 0, $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
        self::assertSame($expectedNote, $fixture['messages']->errors[self::MESSAGE_ID]);

        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->startedAt[self::MESSAGE_ID] = null; // an abandoned claim
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();
        $fixture['job']->processNext(null);
        self::assertNull($fixture['messages']->errors[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    public static function missedEventCases(): array
    {
        return [
            'zero candidates' => [false],
            'mixed candidates' => [true],
            'list zero candidates' => [false, true],
            'list mixed candidates' => [true, true],
        ];
    }

    public function testWarningWriteFailureRemainsFailedAndDoesNotExposePrivateDiagnostics(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $raw = file_get_contents(__DIR__ . '/../../fixtures/emails/unheaded-event-after-intentions.eml');
        self::assertIsString($raw);
        $fixture['storage']->files['private-message.eml'] = $raw;
        $fixture['messages']->parsedFailure = new RuntimeException('Fictional Person Alpha');

        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'An unexpected processing error occurred. Reprocess the message, and contact support if this continues.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertCount(1, $fixture['failureLogger']->failures);
        self::assertStringNotContainsString(
            'Fictional Person Alpha',
            json_encode($fixture['failureLogger']->failures, JSON_THROW_ON_ERROR)
        );
        self::assertSame([], $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    public function testAClaimCountsTheAttemptAndStampsWhenItStarted(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(1, $fixture['messages']->attempts[self::MESSAGE_ID]);
        self::assertSame('2026-09-25 03:00:00', $fixture['messages']->startedAt[self::MESSAGE_ID]);
    }

    public function testARecentClaimIsLeftToItsRunAndTheQueueMovesOn(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->attempts[self::MESSAGE_ID] = 1;
        $fixture['messages']->startedAt[self::MESSAGE_ID] = '2026-09-25 02:55:00';
        $fixture['messages']->add($this->message(id: 42, rawPath: 'later-message.eml'));
        $fixture['storage']->files['later-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('extracting', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(1, $fixture['messages']->attempts[self::MESSAGE_ID]);
        self::assertSame('parsed', $fixture['messages']->statuses[42]);
    }

    public function testAnAbandonedClaimIsRetriedThenMarkedFailedOnceTheAttemptLimitIsReached(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['messages']->add($this->message(id: 42, rawPath: 'later-message.eml'));
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();
        $fixture['storage']->files['later-message.eml'] = $this->validEmail();

        // Two earlier runs died mid-message; the claim is older than the stale cutoff.
        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->attempts[self::MESSAGE_ID] = 2;
        $fixture['messages']->startedAt[self::MESSAGE_ID] = '2026-09-25 02:49:59';
        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(3, $fixture['messages']->attempts[self::MESSAGE_ID]);

        // A third death: the next run fails it instead of retrying, then reaches the next message.
        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->startedAt[self::MESSAGE_ID] = '2026-09-25 02:00:00';
        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(3, $fixture['messages']->attempts[self::MESSAGE_ID]);
        self::assertStringStartsWith(
            'Processing stopped before finishing 3 times',
            (string) $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_ABANDONED,
                'failure_class' => RuntimeException::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertSame('received', $fixture['messages']->statuses[42]);

        $fixture['job']->processNext(null);
        self::assertSame('parsed', $fixture['messages']->statuses[42]);

        // An administrator's reprocess starts the count again.
        self::assertSame([self::MESSAGE_ID], $fixture['messages']->requeueFailedMessages([self::MESSAGE_ID], 'now'));
        $fixture['job']->processNext(null);
        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(1, $fixture['messages']->attempts[self::MESSAGE_ID]);
    }

    public function testFailedMessageCanBeReprocessedFromTheSameStoredFile(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $message = $this->message();
        $fixture['messages']->add($message);
        $fixture['storage']->files['private-message.eml'] = '';

        $firstStep = $fixture['job']->processNext(null);

        self::assertInstanceOf(JobStepResult::class, $firstStep);
        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'The saved email is empty. Restore the original message, then reprocess it.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_RAW_MESSAGE_STORAGE,
                'failure_class' => InboundMessageProcessingFailure::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertSame([], $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);

        self::assertSame(
            [self::MESSAGE_ID],
            $fixture['messages']->requeueFailedMessages([self::MESSAGE_ID], '2026-09-25 04:10:00')
        );
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $secondStep = $fixture['job']->processNext($firstStep->checkpoint());

        self::assertInstanceOf(JobStepResult::class, $secondStep);
        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertNull($fixture['messages']->errors[self::MESSAGE_ID]);
        self::assertSame(self::MESSAGE_ID, $fixture['messages']->records[self::MESSAGE_ID]->id);
        self::assertStringContainsString(
            'community supper',
            strtolower($fixture['messages']->bodies[self::MESSAGE_ID])
        );
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);

        $fixture['messages']->statuses[self::MESSAGE_ID] = 'extracting';
        $fixture['messages']->startedAt[self::MESSAGE_ID] = null; // an abandoned claim
        $fixture['job']->prioritizeMessageIds([self::MESSAGE_ID]);
        $fixture['job']->beginRun();
        $fixture['job']->processNext(null);
        $fixture['job']->clearPrioritizedMessageIds();

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
        self::assertSame(2, $fixture['candidates']->replaceCalls);
    }

    public function testSenderLookupFailureLogsOnlySafeDiagnosticDetails(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['directory']->failure = new RuntimeException('Private sender detail notices@example.test');

        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'The sender could not be checked safely. Contact the website administrator before reprocessing it.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_SENDER_LOOKUP,
                'failure_class' => RuntimeException::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertStringNotContainsString(
            'Private sender detail',
            json_encode($fixture['failureLogger']->failures, JSON_THROW_ON_ERROR)
        );
    }

    public function testBlockedMessageTransitionFailureIsLoggedBeforeItIsMarkedFailed(): void
    {
        $snapshot = new DirectorySnapshot([], [], [[
            'email' => 'blocked@example.test',
            'trust' => 'blocked',
            'parish_id' => 7,
        ]]);
        $fixture = $this->fixture($snapshot);
        $fixture['messages']->add($this->message(senderEmail: 'blocked@example.test'));
        $fixture['candidates']->discardFailure = new RuntimeException('Private message detail');

        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'The blocked message could not be safely ignored. Contact the website administrator before reprocessing it.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_BLOCKED_MESSAGE_TRANSITION,
                'failure_class' => RuntimeException::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertStringNotContainsString(
            'Private message detail',
            json_encode($fixture['failureLogger']->failures, JSON_THROW_ON_ERROR)
        );
    }

    public function testUnknownSendersCreateUnlinkedPendingContactsWithSuggestionOnly(): void
    {
        $clock = new ProcessingClock();
        $directory = new ProcessingDirectorySnapshotProvider(new DirectorySnapshot([], [], []));
        $messages = new ProcessingMessageStore();
        $storage = new ProcessingFileStorage();
        $candidates = new ProcessingCandidateStore();
        $failureLogger = new ProcessingFailureLogger();
        $contactStore = new ProcessingLearningContactStore();
        $senderLearning = new SenderLearningService(
            new ContactService($contactStore, $clock),
            new SenderParishSuggester($directory)
        );
        $job = new InboundMessageProcessingJob(
            $messages,
            $storage,
            new MimeMessageParser(),
            static function () use ($clock, $directory): Pipeline {
                return (new PipelineFactory($clock, $directory))->create();
            },
            $candidates,
            $directory,
            $clock,
            $senderLearning,
            failureLogger: $failureLogger->logFailure(...)
        );

        $messages->add($this->message(senderEmail: 'sender@example.test'));
        $storage->files['private-message.eml'] = str_replace(
            'notices@example.test',
            'sender@example.test',
            $this->validEmail()
        );

        $job->processNext(null);

        self::assertSame('parsed', $messages->statuses[self::MESSAGE_ID]);
        self::assertSame(SenderTrust::PENDING, $contactStore->rows[1]['trust']);
        self::assertSame(0, $contactStore->rows[1]['parish_id']);
        self::assertNull($contactStore->rows[1]['suggested_parish_id']);
        self::assertNull($contactStore->rows[1]['suggestion_source']);
        self::assertNull($contactStore->rows[1]['verified_at']);
        self::assertSame('sender@example.test', $contactStore->rows[1]['email']);
        self::assertCount(1, $candidates->candidates[self::MESSAGE_ID] ?? []);
    }

    public function testEachRunRestartsTheAiWallClockDeadline(): void
    {
        $clock = new ProcessingClock();
        $directory = new ProcessingDirectorySnapshotProvider(new DirectorySnapshot([], [], []));
        $seconds = 0.0;
        $budget = new AiTimeBudget(static function () use (&$seconds): float {
            return $seconds;
        });
        $job = new InboundMessageProcessingJob(
            new ProcessingMessageStore(),
            new ProcessingFileStorage(),
            new MimeMessageParser(),
            static fn (): Pipeline => (new PipelineFactory($clock, $directory))->create(),
            new ProcessingCandidateStore(),
            $directory,
            $clock,
            aiTimeBudget: $budget
        );

        $seconds = 500.0;
        self::assertFalse($budget->allowsRequest(0.0), 'Built long before the run, the budget is spent.');

        $job->beginRun();

        self::assertTrue($budget->allowsRequest(0.0));
    }

    public function testAReplyToAConfirmationEmailChangesThatDraftInsteadOfAddingNewOnes(): void
    {
        foreach ([['Reply applied to event #7.', 0], [null, 1]] as [$note, $expectedCandidates]) {
            $clock = new ProcessingClock();
            $directory = new ProcessingDirectorySnapshotProvider(new DirectorySnapshot([], [], []));
            $messages = new ProcessingMessageStore();
            $storage = new ProcessingFileStorage();
            $candidates = new ProcessingCandidateStore();
            $replies = new class ($note) extends ReplyWithChanges {
                /** @var list<int> */
                public array $handled = [];

                public function __construct(private readonly ?string $note)
                {
                }

                public function handle(int $replyMessageId, Message $reply, ParseOutcome $outcome): ?string
                {
                    $this->handled[] = $replyMessageId;

                    return $this->note;
                }
            };
            $job = new InboundMessageProcessingJob(
                $messages,
                $storage,
                new MimeMessageParser(),
                static fn (): Pipeline => (new PipelineFactory($clock, $directory))->create(),
                $candidates,
                $directory,
                $clock,
                replies: $replies
            );
            $messages->add($this->message());
            $storage->files['private-message.eml'] = $this->validEmail();

            $job->processNext(null);

            self::assertSame([self::MESSAGE_ID], $replies->handled);
            self::assertSame('parsed', $messages->statuses[self::MESSAGE_ID]);
            self::assertSame($note, $messages->errors[self::MESSAGE_ID]);
            self::assertCount($expectedCandidates, $candidates->candidates[self::MESSAGE_ID] ?? []);
        }
    }

    public function testAMessageRecordsWhenItsParishWasHeardFromButAnAutoReplyOrAFailureDoesNot(): void
    {
        foreach ([
            [false, null, 1, '2026-09-25T02:00:00+00:00', '2026-09-25T02:00:00+00:00'],
            [true, null, 0, '2026-09-25T02:00:00+00:00', ''],
            [false, new RuntimeException('down'), 1, '2026-09-25T02:00:00+00:00', '2026-09-25T02:00:00+00:00'],
            // A Date header in the future (a wrong clock or a forgery) counts as the time it was processed.
            [false, null, 1, '2099-01-01T00:00:00+00:00', '2026-09-25T05:00:00+02:00'],
        ] as [$autoReply, $failure, $calls, $dated, $heardAt]) {
            $clock = new ProcessingClock();
            $directory = new ProcessingDirectorySnapshotProvider(new DirectorySnapshot([], [], []));
            $messages = new ProcessingMessageStore();
            $storage = new ProcessingFileStorage();
            $logger = new ProcessingFailureLogger();
            $activity = new class ($failure) extends ParishActivity {
                /** @var list<array{string, string}> */
                public array $heard = [];

                public function __construct(private readonly ?Throwable $failure)
                {
                }

                public function heardFrom(string $email, DateTimeImmutable $at): void
                {
                    $this->heard[] = [$email, $at->format(DATE_ATOM)];
                    if ($this->failure !== null) {
                        throw $this->failure;
                    }
                }
            };
            $job = new InboundMessageProcessingJob(
                $messages,
                $storage,
                new MimeMessageParser(),
                static fn (): Pipeline => (new PipelineFactory($clock, $directory))->create(),
                new ProcessingCandidateStore(),
                $directory,
                $clock,
                failureLogger: $logger->logFailure(...),
                activity: $activity
            );
            $messages->add($this->message(isAutoReply: $autoReply, receivedAt: new DateTimeImmutable($dated)));
            $storage->files['private-message.eml'] = $this->validEmail();

            $job->processNext(null);

            self::assertCount($calls, $activity->heard);
            if ($calls === 1) {
                self::assertSame(['notices@example.test', $heardAt], $activity->heard[0]);
            }
            // Monitoring never stops the message being processed.
            self::assertContains($messages->statuses[self::MESSAGE_ID], ['parsed', 'ignored']);
            self::assertSame(
                $failure === null ? [] : [InboundMessageProcessingFailure::CONTEXT_PARISH_ACTIVITY],
                array_column($logger->failures, 'context')
            );
        }
    }

    public function testStoredAndDecodedFromMismatchFailsBeforeCandidateOrContactWrites(): void
    {
        $clock = new ProcessingClock();
        $directory = new ProcessingDirectorySnapshotProvider(new DirectorySnapshot([], [], []));
        $messages = new ProcessingMessageStore();
        $storage = new ProcessingFileStorage();
        $candidates = new ProcessingCandidateStore();
        $failureLogger = new ProcessingFailureLogger();
        $contactStore = new ProcessingLearningContactStore();
        $senderLearning = new SenderLearningService(
            new ContactService($contactStore, $clock),
            new SenderParishSuggester($directory)
        );
        $job = new InboundMessageProcessingJob(
            $messages,
            $storage,
            new MimeMessageParser(),
            static function () use ($clock, $directory): Pipeline {
                return (new PipelineFactory($clock, $directory))->create();
            },
            $candidates,
            $directory,
            $clock,
            $senderLearning,
            failureLogger: $failureLogger->logFailure(...)
        );

        $messages->add($this->message(senderEmail: 'stored@example.test'));
        $storage->files['private-message.eml'] = $this->validEmail();

        $job->processNext(null);

        self::assertSame('failed', $messages->statuses[self::MESSAGE_ID]);
        self::assertSame([], $contactStore->rows);
        self::assertSame([], $candidates->candidates[self::MESSAGE_ID] ?? []);
        self::assertSame(0, $candidates->replaceCalls);
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_SENDER_LEARNING,
                'failure_class' => RuntimeException::class,
            ]],
            $failureLogger->failures
        );
    }

    public function testUnexpectedProcessingFailureLogsOnlySafeDiagnosticDetails(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []), pipelineFactoryThrows: true);
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'An unexpected processing error occurred. Reprocess the message, and contact support if this continues.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_PROCESSING,
                'failure_class' => RuntimeException::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertStringNotContainsString(
            'Private pipeline detail',
            json_encode($fixture['failureLogger']->failures, JSON_THROW_ON_ERROR)
        );
    }

    public function testWrappedCandidateStorageFailureLogsCauseClassWithoutItsMessage(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();
        $fixture['candidates']->replaceFailure = new RuntimeException('Private candidate detail');

        $fixture['job']->processNext(null);

        self::assertSame('failed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'The parsed event details could not be saved. Reprocess the message, and contact support if this continues.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(
            [[
                'message_id' => self::MESSAGE_ID,
                'context' => InboundMessageProcessingFailure::CONTEXT_CANDIDATE_STORAGE,
                'failure_class' => RuntimeException::class,
            ]],
            $fixture['failureLogger']->failures
        );
        self::assertStringNotContainsString(
            'Private candidate detail',
            json_encode($fixture['failureLogger']->failures, JSON_THROW_ON_ERROR)
        );
    }

    public function testBlockedSenderIsIgnoredWithoutReadingOrPersistingCandidates(): void
    {
        $snapshot = new DirectorySnapshot([], [], [[
            'email' => 'blocked@example.test',
            'trust' => 'blocked',
            'parish_id' => 7,
        ]]);
        $fixture = $this->fixture($snapshot);
        $fixture['messages']->add($this->message(senderEmail: 'blocked@example.test'));

        $fixture['job']->processNext(null);

        self::assertSame('ignored', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'This message was ignored because its sender is blocked.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame(0, $fixture['storage']->readCount);
        self::assertSame([], $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
    }

    public function testAutomatedMailWithAnEventCandidateIsParsedWithoutSendingConfirmation(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message(isAutoReply: true));
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertNull($fixture['messages']->errors[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    public function testAutomatedMailWithoutAnEventCandidateIsIgnored(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message(isAutoReply: true));
        $fixture['storage']->files['private-message.eml'] = $this->automatedEmailWithoutEvent();

        $fixture['job']->processNext(null);

        self::assertSame('ignored', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertSame(
            'This automated or mailing-list message did not contain an event to review.',
            $fixture['messages']->errors[self::MESSAGE_ID]
        );
        self::assertSame([], $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
    }

    /**
     * @return array{
     *     job: InboundMessageProcessingJob,
     *     messages: ProcessingMessageStore,
     *     storage: ProcessingFileStorage,
     *     candidates: ProcessingCandidateStore,
     *     directory: ProcessingDirectorySnapshotProvider,
     *     failureLogger: ProcessingFailureLogger,
     *     ocrStore: ProcessingImageExtractionStore|null
     * }
     */
    private function fixture(
        DirectorySnapshot $snapshot,
        bool $pipelineFactoryThrows = false,
        ?PdfTextEnrichmentService $pdfTextEnrichment = null,
        ?ProcessingImageExtractionStore $ocrStore = null,
        bool $ocrEnabled = true
    ): array {
        $clock = new ProcessingClock();
        $directory = new ProcessingDirectorySnapshotProvider($snapshot);
        $pipelineFactory = new PipelineFactory($clock, $directory);
        $messages = new ProcessingMessageStore();
        $storage = new ProcessingFileStorage();
        $candidates = new ProcessingCandidateStore();
        $failureLogger = new ProcessingFailureLogger();
        $createPipeline = static function () use ($pipelineFactory, $pipelineFactoryThrows): Pipeline {
            if ($pipelineFactoryThrows) {
                throw new RuntimeException('Private pipeline detail');
            }

            return $pipelineFactory->create();
        };
        $ocrTextEnrichment = $ocrStore === null
            ? null
            : new OcrTextEnrichmentService(
                $ocrStore,
                static fn (): ?ProcessingOcrTextExtractor => $ocrEnabled ? $ocrStore->provider : null,
                $ocrStore->storage,
                OcrExtractionLimits::defaults()
            );
        $job = new InboundMessageProcessingJob(
            $messages,
            $storage,
            new MimeMessageParser(),
            $createPipeline,
            $candidates,
            $directory,
            $clock,
            pdfTextEnrichment: $pdfTextEnrichment,
            ocrTextEnrichment: $ocrTextEnrichment,
            failureLogger: $failureLogger->logFailure(...)
        );

        return [
            'job' => $job,
            'messages' => $messages,
            'storage' => $storage,
            'candidates' => $candidates,
            'directory' => $directory,
            'failureLogger' => $failureLogger,
            'ocrStore' => $ocrStore,
        ];
    }

    public function testAnEventSentOnlyAsAPdfStillProducesACandidate(): void
    {
        $fixture = $this->fixture(
            new DirectorySnapshot([], [], []),
            pdfTextEnrichment: $this->pdfEnrichment('bulletin.pdf', PdfExtractionResult::extracted(
                "Parish Retreat Day\nSaturday 17 October 2026 from 9am to 3pm at Example Parish Hall.",
                1
            ))
        );
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->emailWithoutAnEvent();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertNotSame([], $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
        self::assertStringContainsString(
            'Parish Retreat Day',
            $fixture['messages']->bodies[self::MESSAGE_ID]
        );
    }

    public function testAnUnreadablePdfDoesNotStopTheEmailBeingParsed(): void
    {
        $fixture = $this->fixture(
            new DirectorySnapshot([], [], []),
            pdfTextEnrichment: $this->pdfEnrichment('scan.pdf', PdfExtractionResult::noTextLayer(1))
        );
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    public function testMessagesAreProcessedWhenPdfEnrichmentIsNotConfigured(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    /**
     * An event that exists only as words inside a poster image must reach the
     * parser, otherwise the parish is told to retype something they already
     * sent as a picture.
     */
    public function testAnEventSentOnlyAsAPosterStillProducesACandidate(): void
    {
        $fixture = $this->fixture(
            new DirectorySnapshot([], [], []),
            ocrStore: $this->ocrStore(OcrExtractionResult::extracted(
                "Parish Retreat Day\nSaturday 17 October 2026 from 9am to 3pm at Example Parish Hall.",
                OcrExtractionResult::METHOD_OCR_EXTERNAL
            ))
        );
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->emailWithoutAnEvent();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertNotSame([], $fixture['candidates']->candidates[self::MESSAGE_ID] ?? []);
        self::assertStringContainsString(
            'Parish Retreat Day',
            $fixture['messages']->bodies[self::MESSAGE_ID]
        );
        self::assertStringContainsString(
            OcrTextEnrichmentService::SECTION_HEADING,
            $fixture['messages']->bodies[self::MESSAGE_ID],
            'read text is marked, so an operator knows a date came out of a photograph'
        );
        self::assertSame(
            OcrExtractionResult::STATUS_EXTRACTED,
            $fixture['ocrStore']->recorded[1]->status
        );
    }

    /**
     * "Always falls back" is the load-bearing requirement of optional OCR. Each
     * way the third party can let us down has to leave the email around the
     * poster exactly as it would have been with OCR switched off entirely: a
     * parsed message, the ordinary candidate, and a recorded reason.
     *
     * @param ProcessingImageExtractionStore|null $ocrStore
     */
    #[DataProvider('waysTheOcrServiceCanLetUsDown')]
    public function testAnUnreadablePosterDoesNotStopTheEmailBeingParsed(
        ?OcrExtractionResult $result,
        bool $available,
        bool $ocrEnabled,
        ?string $storedStatus
    ): void {
        $fixture = $this->fixture(
            new DirectorySnapshot([], [], []),
            ocrStore: $this->ocrStore($result, $available),
            ocrEnabled: $ocrEnabled
        );
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame(
            'parsed',
            $fixture['messages']->statuses[self::MESSAGE_ID],
            'an OCR failure must never stop the email being processed'
        );
        self::assertCount(
            1,
            $fixture['candidates']->candidates[self::MESSAGE_ID],
            'the fallback is the ordinary parse, not a blank candidate'
        );
        self::assertStringNotContainsString(
            OcrTextEnrichmentService::SECTION_HEADING,
            $fixture['messages']->bodies[self::MESSAGE_ID] ?? '',
            'nothing is appended when no words were read'
        );

        if ($storedStatus === null) {
            // Two cases record nothing at all, both deliberately: an operator
            // who declined, and an operator who simply has not added a key
            // yet. In both the poster stays `pending`, so it can still be read
            // the moment OCR is switched on — burning the row would make an
            // unreadable poster permanently unreadable.
            self::assertSame([], $fixture['ocrStore']->recorded);
            self::assertSame([], $fixture['ocrStore']->provider->requestedPaths);

            return;
        }

        self::assertSame(
            $storedStatus,
            $fixture['ocrStore']->recorded[1]->status,
            'the outcome is stored so the poster is not offered again next tick'
        );
        self::assertNotNull(
            $fixture['ocrStore']->recorded[1]->reason,
            'a poster that produced nothing explains itself to the operator'
        );
    }

    public static function waysTheOcrServiceCanLetUsDown(): iterable
    {
        yield 'the service times out' => [
            OcrExtractionResult::skippedTimeout(20),
            true,
            true,
            OcrExtractionResult::STATUS_SKIPPED_TIMEOUT,
        ];

        yield 'the service rate-limits us' => [
            OcrExtractionResult::rateLimited('The daily OCR limit was reached.'),
            true,
            true,
            OcrExtractionResult::STATUS_SKIPPED_RATE_LIMIT,
        ];

        yield 'the service fails outright' => [
            OcrExtractionResult::failed('The OCR service replied with an error.'),
            true,
            true,
            OcrExtractionResult::STATUS_FAILED,
        ];

        yield 'the poster is too large to send' => [
            OcrExtractionResult::skippedSize(20_000_000, 15_000_000),
            true,
            true,
            OcrExtractionResult::STATUS_SKIPPED_SIZE,
        ];

        yield 'the poster has no readable text' => [
            OcrExtractionResult::noTextFound(),
            true,
            true,
            OcrExtractionResult::STATUS_NO_TEXT,
        ];

        yield 'no API key is configured' => [
            null,
            false,
            true,
            null,
        ];

        yield 'the operator declined to send posters to a third party' => [
            OcrExtractionResult::extracted('never used'),
            true,
            false,
            null,
        ];
    }

    public function testAnUnreadableAttachmentTableDoesNotStopTheEmailBeingParsed(): void
    {
        $fixture = $this->fixture(
            new DirectorySnapshot([], [], []),
            ocrStore: $this->ocrStore(
                OcrExtractionResult::extracted('never used'),
                findFailure: new RuntimeException('The attachment table is unavailable.')
            )
        );
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
        self::assertSame([], $fixture['failureLogger']->failures);
    }

    public function testMessagesAreProcessedWhenOcrEnrichmentIsNotConfigured(): void
    {
        $fixture = $this->fixture(new DirectorySnapshot([], [], []));
        $fixture['messages']->add($this->message());
        $fixture['storage']->files['private-message.eml'] = $this->validEmail();

        $fixture['job']->processNext(null);

        self::assertSame('parsed', $fixture['messages']->statuses[self::MESSAGE_ID]);
        self::assertCount(1, $fixture['candidates']->candidates[self::MESSAGE_ID]);
    }

    private function ocrStore(
        ?OcrExtractionResult $result,
        bool $available = true,
        ?Throwable $findFailure = null
    ): ProcessingImageExtractionStore {
        return new ProcessingImageExtractionStore(
            new ProcessingOcrTextExtractor($result ?? OcrExtractionResult::noTextFound(), $available),
            new ProcessingFileStorage(attachmentPaths: ['poster.png' => '/var/private/poster.png']),
            $findFailure
        );
    }

    private function pdfEnrichment(string $filename, PdfExtractionResult $result): PdfTextEnrichmentService
    {
        return new PdfTextEnrichmentService(
            new ProcessingAttachmentExtractionStore([
                new StoredPdfAttachment(1, $filename, 'a.pdf', 'pending', 'none'),
            ]),
            new ProcessingPdfTextExtractor($result),
            new ProcessingFileStorage(attachmentPaths: ['a.pdf' => '/var/private/a.pdf']),
            PdfExtractionLimits::defaults()
        );
    }

    private function emailWithoutAnEvent(): string
    {
        return implode("\r\n", [
            'From: Example Parish Office <notices@example.test>',
            'To: intake@example.test',
            'Date: Fri, 25 Sep 2026 04:00:00 +0000',
            'Message-ID: <processing-test@example.test>',
            'Subject: Example Parish community supper',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Parish: Example Parish',
            'The programme for the coming month is attached as a PDF.',
            '',
        ]);
    }

    private function message(
        ?string $senderEmail = 'notices@example.test',
        bool $isAutoReply = false,
        int $id = self::MESSAGE_ID,
        string $rawPath = 'private-message.eml',
        ?DateTimeImmutable $receivedAt = null
    ): InboundMessageProcessingRecord {
        return new InboundMessageProcessingRecord(
            $id,
            17,
            $id === self::MESSAGE_ID ? '<processing-test@example.test>' : '<processing-test-' . $id . '@example.test>',
            $senderEmail,
            'Example Notices',
            'Example Parish community supper',
            $receivedAt ?? new DateTimeImmutable('2026-09-25T04:00:00+00:00'),
            $rawPath,
            $isAutoReply
        );
    }

    private function validEmail(): string
    {
        return implode("\r\n", [
            'From: Example Parish Office <notices@example.test>',
            'To: intake@example.test',
            'Date: Fri, 25 Sep 2026 04:00:00 +0000',
            'Message-ID: <processing-test@example.test>',
            'Subject: Example Parish community supper',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Parish: Example Parish',
            'Please join the community supper on 12 October 2026 at 18:30 at Example Parish Hall.',
            '',
        ]);
    }

    private function automatedEmailWithoutEvent(): string
    {
        return implode("\r\n", [
            'From: Example Parish Office <no-reply@example.test>',
            'To: intake@example.test',
            'Date: Fri, 25 Sep 2026 04:00:00 +0000',
            'Message-ID: <automated-processing-test@example.test>',
            'Subject: Automatic reply',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            '',
        ]);
    }
}

final class ProcessingMessageStore extends InboundMessageStore
{
    public ?Throwable $parsedFailure = null;

    /** @var array<int, InboundMessageProcessingRecord> */
    public array $records = [];

    /** @var array<int, string> */
    public array $statuses = [];

    /** @var array<int, string|null> */
    public array $errors = [];

    /** @var array<int, string> */
    public array $bodies = [];

    /** @var array<int, int> */
    public array $attempts = [];

    /** @var array<int, string|null> */
    public array $startedAt = [];

    public function __construct()
    {
    }

    public function add(InboundMessageProcessingRecord $message): void
    {
        $this->records[$message->id] = $message;
        $this->statuses[$message->id] = 'received';
        $this->errors[$message->id] = null;
    }

    public function findNextForProcessing(string $staleBefore): ?InboundMessageProcessingRecord
    {
        ksort($this->records);

        foreach (array_keys($this->records) as $id) {
            if ($this->claimable($id, $staleBefore)) {
                return $this->withAttempts($id);
            }
        }

        return null;
    }

    public function findForProcessingById(int $messageId): ?InboundMessageProcessingRecord
    {
        return isset($this->records[$messageId])
            && in_array($this->statuses[$messageId], ['received', 'extracting'], true)
                ? $this->withAttempts($messageId)
                : null;
    }

    public function markExtracting(int $messageId, string $timestamp, string $staleBefore): bool
    {
        if (! isset($this->records[$messageId]) || ! $this->claimable($messageId, $staleBefore)) {
            return false;
        }

        $this->statuses[$messageId] = 'extracting';
        $this->errors[$messageId] = null;
        $this->attempts[$messageId] = ($this->attempts[$messageId] ?? 0) + 1;
        $this->startedAt[$messageId] = $timestamp;

        return true;
    }

    /** Mirrors the repository: received, or extracting with a missing or stale start time. */
    private function claimable(int $id, string $staleBefore): bool
    {
        return $this->statuses[$id] === 'received'
            || (
                $this->statuses[$id] === 'extracting'
                && (($this->startedAt[$id] ?? null) === null || $this->startedAt[$id] < $staleBefore)
            );
    }

    private function withAttempts(int $id): InboundMessageProcessingRecord
    {
        $record = $this->records[$id];

        return new InboundMessageProcessingRecord(
            $record->id,
            $record->sourceId,
            $record->externalId,
            $record->senderEmail,
            $record->senderName,
            $record->subject,
            $record->receivedAt,
            $record->rawPath,
            $record->isAutoReply,
            $this->attempts[$id] ?? 0
        );
    }

    public function markIgnored(int $messageId, string $reason, string $timestamp): bool
    {
        if ($this->findForProcessingById($messageId) === null) {
            return false;
        }

        $this->statuses[$messageId] = 'ignored';
        $this->errors[$messageId] = $reason;

        return true;
    }

    public function markParsed(int $messageId, string $bodyText, string $timestamp, ?string $operatorNote = null): bool
    {
        if ($this->parsedFailure !== null) {
            throw $this->parsedFailure;
        }

        if (($this->statuses[$messageId] ?? null) !== 'extracting') {
            return false;
        }

        $this->statuses[$messageId] = 'parsed';
        $this->errors[$messageId] = $operatorNote;
        $this->bodies[$messageId] = $bodyText;

        return true;
    }

    public function markFailed(int $messageId, string $reason, string $timestamp): bool
    {
        if (! in_array($this->statuses[$messageId] ?? null, ['received', 'extracting'], true)) {
            return false;
        }

        $this->statuses[$messageId] = 'failed';
        $this->errors[$messageId] = $reason;

        return true;
    }

    public function requeueFailedMessages(array $messageIds, string $timestamp): array
    {
        $requeued = [];

        foreach ($messageIds as $messageId) {
            if (($this->statuses[$messageId] ?? null) !== 'failed') {
                continue;
            }

            $this->statuses[$messageId] = 'received';
            $this->errors[$messageId] = null;
            $this->attempts[$messageId] = 0;
            $this->startedAt[$messageId] = null;
            $requeued[] = $messageId;
        }

        return $requeued;
    }
}

final class ProcessingFileStorage extends PrivateStorage
{
    public int $readCount = 0;

    /**
     * @param array<string, string> $files
     * @param array<string, string>|null $attachmentPaths
     */
    public function __construct(
        public array $files = [],
        public ?array $attachmentPaths = null,
    ) {
    }

    public function readRawMessage(string $relativePath): string
    {
        ++$this->readCount;

        if (! array_key_exists($relativePath, $this->files)) {
            throw new RuntimeException('The scripted raw file is missing.');
        }

        return $this->files[$relativePath];
    }

    public function resolveAttachmentPath(string $relativePath): string
    {
        if ($this->attachmentPaths === null) {
            throw new RuntimeException('The processing job must not read attachments directly.');
        }

        return $this->attachmentPaths[$relativePath]
            ?? throw new RuntimeException('The stored inbound attachment is missing.');
    }

    public function storeRawMessage(string $rawMessage): string
    {
        throw new RuntimeException('The processing job must not store a second raw message.');
    }

    public function storeAttachment(string $content, string $extension): string
    {
        throw new RuntimeException('The processing job must not replace attachments.');
    }

    public function delete(string $relativePath): void
    {
        throw new RuntimeException('The processing job must not delete stored files.');
    }
}

final class ProcessingAttachmentExtractionStore extends AttachmentExtractionStore
{
    /** @var array<int, PdfExtractionResult> */
    public array $recorded = [];

    /**
     * @param list<StoredPdfAttachment> $attachments
     */
    public function __construct(private readonly array $attachments)
    {
    }

    public function findPendingPdfsForMessage(int $messageId): array
    {
        return $this->attachments;
    }

    public function recordResult(int $attachmentId, PdfExtractionResult $result): void
    {
        $this->recorded[$attachmentId] = $result;
    }
}

final class ProcessingOcrTextExtractor extends OcrSpaceProvider
{
    /** @var list<string> */
    public array $requestedPaths = [];

    public function __construct(
        private readonly OcrExtractionResult $result,
        private readonly bool $available = true
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function extractText(string $filePath, int $timeoutSeconds): OcrExtractionResult
    {
        $this->requestedPaths[] = $filePath;

        return $this->result;
    }
}

final class ProcessingImageExtractionStore extends ImageExtractionStore
{
    /** @var array<int, OcrExtractionResult> */
    public array $recorded = [];

    public ?Throwable $findFailure = null;

    public function __construct(
        public readonly ProcessingOcrTextExtractor $provider,
        public readonly ProcessingFileStorage $storage,
        ?Throwable $findFailure = null
    ) {
        $this->findFailure = $findFailure;
    }

    public function findPendingImagesForMessage(int $messageId): array
    {
        if ($this->findFailure !== null) {
            throw $this->findFailure;
        }

        return [new StoredImageAttachment(1, 'poster.png', 'poster.png', 'pending', 'none', 40_000, 'image/png')];
    }

    public function recordResult(int $attachmentId, OcrExtractionResult $result): void
    {
        $this->recorded[$attachmentId] = $result;
    }
}

final class ProcessingPdfTextExtractor extends PrinsFrankPdfTextExtractor
{
    /** @var list<string> */
    public array $requestedPaths = [];

    public function __construct(private readonly PdfExtractionResult $result)
    {
    }

    public function extract(string $absolutePath, PdfExtractionLimits $limits): PdfExtractionResult
    {
        $this->requestedPaths[] = $absolutePath;

        return $this->result;
    }
}

final class ProcessingCandidateStore extends EventCandidateStore
{
    /** @var array<int, array<int, array<string, mixed>>> */
    public array $candidates = [];

    public int $replaceCalls = 0;

    public ?RuntimeException $replaceFailure = null;

    public ?RuntimeException $discardFailure = null;

    public function __construct()
    {
    }

    public function replaceDraftCandidatesForMessage(
        int $messageId,
        ParseOutcome $outcome,
        string $timestamp
    ): void {
        if ($this->replaceFailure !== null) {
            throw $this->replaceFailure;
        }

        ++$this->replaceCalls;
        $this->candidates[$messageId] = [];

        foreach ($outcome->getCandidates() as $candidate) {
            $blockIndex = $candidate->getBlockIndex();

            if ($blockIndex === null) {
                throw new RuntimeException('A candidate has no source block index.');
            }

            $this->candidates[$messageId][$blockIndex] = $candidate->toArray();
        }
    }

    public function discardDraftCandidatesForMessage(int $messageId, string $timestamp): void
    {
        if ($this->discardFailure !== null) {
            throw $this->discardFailure;
        }

        $this->candidates[$messageId] = [];
    }
}

final class ProcessingFailureLogger
{
    /**
     * @var list<array{message_id: int, context: string, failure_class: string}>
     */
    public array $failures = [];

    public function logFailure(int $messageId, string $context, string $failureClass): void
    {
        $this->failures[] = [
            'message_id' => $messageId,
            'context' => $context,
            'failure_class' => $failureClass,
        ];
    }
}

final class ProcessingDirectorySnapshotProvider implements DirectorySnapshotProviderInterface
{
    public ?RuntimeException $failure = null;

    public function __construct(private DirectorySnapshot $snapshot)
    {
    }

    public function getSnapshot(): DirectorySnapshot
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->snapshot;
    }
}

final class ProcessingClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            '2026-09-25T05:00:00+02:00',
            new DateTimeZone('Africa/Johannesburg')
        );
    }
}

final class ProcessingLearningContactStore extends \ADCT\ParishIntake\Directory\ParishContactRepository
{
    public function __construct()
    {
    }

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    private int $nextId = 1;

    public function findByEmail(string $email): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => $row['email'] === strtolower(trim($email))
        ));
    }

    public function savePendingSender(
        string $email,
        ?int $suggestedParishId,
        ?string $source,
        string $timestamp
    ): void {
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'parish_id' => 0,
            'email' => strtolower(trim($email)),
            'display_name' => '',
            'role_label' => '',
            'receives_reminders' => 0,
            'trust' => SenderTrust::PENDING,
            'verified_at' => null,
            'suggested_parish_id' => $suggestedParishId,
            'suggestion_source' => $source,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    public function findLink(int $contactId, int $parishId): ?array
    {
        $row = $this->rows[$contactId] ?? null;

        return is_array($row) && (int) $row['parish_id'] === $parishId ? $row : null;
    }

    public function findForParish(int $parishId): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => (int) $row['parish_id'] === $parishId
        ));
    }

    public function saveLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): void {
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'parish_id' => $parishId,
            'email' => strtolower(trim($email)),
            'display_name' => $displayName,
            'role_label' => $roleLabel,
            'receives_reminders' => $receivesReminders ? 1 : 0,
            'trust' => $trust,
            'verified_at' => $verifiedAt,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    public function savePendingLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $timestamp
    ): int {
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'parish_id' => $parishId,
            'email' => strtolower(trim($email)),
            'display_name' => $displayName,
            'role_label' => $roleLabel,
            'receives_reminders' => $receivesReminders ? 1 : 0,
            'trust' => \ADCT\ParishIntake\Core\Directory\SenderTrust::PENDING,
            'verified_at' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        return 1;
    }

    public function updateLink(
        int $contactId,
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        return 0;
    }

    public function deleteLink(int $contactId, int $parishId): int
    {
        return 0;
    }

    public function setTrustForEmail(
        string $email,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        $updated = 0;
        $normalized = strtolower(trim($email));

        foreach ($this->rows as $id => $row) {
            if ($row['email'] === $normalized) {
                $this->rows[$id]['trust'] = $trust;
                $this->rows[$id]['verified_at'] = $verifiedAt;
                $this->rows[$id]['updated_at'] = $timestamp;
                ++$updated;
            }
        }

        return $updated;
    }
}
