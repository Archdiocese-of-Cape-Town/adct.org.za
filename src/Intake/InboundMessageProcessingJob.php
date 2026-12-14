<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Confirm\ReplyWithChanges;
use ADCT\ParishIntake\Core\Directory\DirectoryLookup;
use ADCT\ParishIntake\Directory\ParishActivity;
use ADCT\ParishIntake\Core\Directory\EmailAddress;
use ADCT\ParishIntake\Directory\SenderLearningService;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ingestion\MimeMessageParser;
use ADCT\ParishIntake\Core\Parsing\Ai\AiTimeBudget;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\ParseOutcome;
use ADCT\ParishIntake\Core\Parsing\Pipeline;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Ports\DirectorySnapshotProviderInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\Ocr\OcrTextEnrichmentService;
use ADCT\ParishIntake\Intake\Pdf\PdfTextEnrichmentService;
use Closure;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Turns stored messages into draft candidates: MIME decode, PDF and OCR text, parse, save.
 * A message whose processing keeps dying is marked failed after MAX_PROCESSING_ATTEMPTS claims.
 */
final class InboundMessageProcessingJob extends Job
{
    public const DEFAULT_INTERVAL_SECONDS = 600;
    public const MAX_REPROCESS_BATCH = InboundMessageStore::MAX_REPROCESS_BATCH;
    /** A message whose processing was claimed this often without finishing is marked failed. */
    public const MAX_PROCESSING_ATTEMPTS = 3;
    /** An extracting claim older than this is treated as abandoned (PHP died mid-message). */
    public const STALE_CLAIM_SECONDS = 600;

    /** @var Closure(): Pipeline */
    private Closure $pipelineFactory;

    private DirectoryLookup $directoryLookup;

    /** @var Closure(int, string, string): void */
    private Closure $failureLogger;

    /** @var list<int> */
    private array $prioritizedMessageIds = [];

    private int $nextPrioritizedMessage = 0;

    /**
     * @param callable(): Pipeline $pipelineFactory
     * @param (callable(int $messageId, string $context, string $failureClass): void)|null $failureLogger
     */
    public function __construct(
        private InboundMessageStore $messages,
        private PrivateStorage $storage,
        private MimeMessageParser $mimeParser,
        callable $pipelineFactory,
        private EventCandidateStore $candidates,
        DirectorySnapshotProviderInterface $directorySnapshots,
        private ClockInterface $clock,
        private ?SenderLearningService $senderLearning = null,
        private ?PdfTextEnrichmentService $pdfTextEnrichment = null,
        private ?OcrTextEnrichmentService $ocrTextEnrichment = null,
        ?callable $failureLogger = null,
        private ?AiTimeBudget $aiTimeBudget = null,
        private ?ReplyWithChanges $replies = null,
        private ?ParishActivity $activity = null
    ) {
        parent::__construct(
            'process_inbound_messages',
            'Process inbound messages',
            self::DEFAULT_INTERVAL_SECONDS
        );
        $this->pipelineFactory = Closure::fromCallable($pipelineFactory);
        $this->directoryLookup = new DirectoryLookup($directorySnapshots);
        $this->failureLogger = Closure::fromCallable($failureLogger ?? self::logToErrorLog(...));
    }

    /** Logs only diagnostic metadata: never the message's text or sender. */
    public static function logToErrorLog(int $messageId, string $context, string $failureClass): void
    {
        error_log(sprintf(
            '[ADCT Parish Intake] Inbound message processing failed (message_id=%d context=%s exception=%s).',
            $messageId,
            $context,
            $failureClass
        ));
    }

    /**
     * Prioritize a bounded set for an administrator-triggered reprocess run.
     *
     * @param list<int> $messageIds
     */
    public function prioritizeMessageIds(array $messageIds): void
    {
        if (count($messageIds) > self::MAX_REPROCESS_BATCH) {
            throw new InvalidArgumentException('The reprocess batch exceeds its maximum size.');
        }

        $uniqueIds = [];

        foreach ($messageIds as $messageId) {
            if (! is_int($messageId) || $messageId < 1) {
                throw new InvalidArgumentException('A reprocess batch contains an invalid message ID.');
            }

            $uniqueIds[$messageId] = $messageId;
        }

        $this->prioritizedMessageIds = array_values($uniqueIds);
        $this->nextPrioritizedMessage = 0;
    }

    public function clearPrioritizedMessageIds(): void
    {
        $this->prioritizedMessageIds = [];
        $this->nextPrioritizedMessage = 0;
    }

    public function beginRun(): void
    {
        $this->nextPrioritizedMessage = 0;
        // The AI deadline counts from the lock, not from the first AI call.
        $this->aiTimeBudget?->startRun();
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $message = $this->nextMessage();

        if ($message === null) {
            return null;
        }

        if ($message->attempts >= self::MAX_PROCESSING_ATTEMPTS) {
            $this->logFailure(
                $message->id,
                InboundMessageProcessingFailure::CONTEXT_ABANDONED,
                new RuntimeException('Processing stopped before finishing on every attempt.')
            );
            $this->markFailed($message, sprintf(
                'Processing stopped before finishing %d times (the server may have run out of memory or time). '
                . 'Check the original email, then reprocess it.',
                $message->attempts
            ));

            return JobStepResult::continueAt($checkpoint);
        }

        try {
            $senderIsBlocked = $this->senderIsBlocked($message);
        } catch (Throwable $failure) {
            $this->logFailure(
                $message->id,
                InboundMessageProcessingFailure::CONTEXT_SENDER_LOOKUP,
                $failure
            );
            $this->markFailed(
                $message,
                'The sender could not be checked safely. Contact the website administrator before reprocessing it.'
            );

            return JobStepResult::continueAt($checkpoint);
        }

        if ($senderIsBlocked) {
            try {
                $this->candidates->discardDraftCandidatesForMessage($message->id, $this->timestamp());
                $this->requireTransition(
                    $this->messages->markIgnored(
                        $message->id,
                        'This message was ignored because its sender is blocked.',
                        $this->timestamp()
                    ),
                    InboundMessageRecord::STATUS_IGNORED
                );

                return JobStepResult::continueAt($checkpoint);
            } catch (Throwable $failure) {
                $this->logFailure(
                    $message->id,
                    InboundMessageProcessingFailure::CONTEXT_BLOCKED_MESSAGE_TRANSITION,
                    $failure
                );
                $this->markFailed(
                    $message,
                    'The blocked message could not be safely ignored. Contact the website administrator before reprocessing it.'
                );

                return JobStepResult::continueAt($checkpoint);
            }
        }

        if (! $this->messages->markExtracting($message->id, $this->timestamp(), $this->staleBefore())) {
            return JobStepResult::continueAt($checkpoint);
        }

        // ADR 0030: the parish has been heard from, whatever the parser makes of it. Never stops processing.
        // The Date header is the sender's, so a future one counts as now (it could otherwise silence reminders for good).
        if ($this->activity !== null && ! $message->isAutoReply && $message->receivedAt !== null && $message->senderEmail !== null) {
            try {
                $this->activity->heardFrom($message->senderEmail, min($message->receivedAt, $this->clock->now()));
            } catch (Throwable $failure) {
                $this->logFailure($message->id, InboundMessageProcessingFailure::CONTEXT_PARISH_ACTIVITY, $failure);
            }
        }

        try {
            $rawMessage = $this->readRawMessage($message);

            try {
                $parsedMessage = $this->mimeParser->parse(
                    $rawMessage,
                    $message->externalId
                );
            } catch (Throwable $failure) {
                throw new InboundMessageProcessingFailure(
                    'The saved email could not be decoded. Check the original message format, then reprocess it.',
                    InboundMessageProcessingFailure::CONTEXT_MIME_DECODE,
                    $failure
                );
            }

            if ($message->receivedAt === null) {
                throw new InboundMessageProcessingFailure(
                    'The stored receive date is missing or invalid. Check the message record before reprocessing it.',
                    InboundMessageProcessingFailure::CONTEXT_MESSAGE_METADATA
                );
            }

            $parsedMessage = $parsedMessage->withReceivedAt($message->receivedAt);

            if ($this->senderLearning !== null && ! $message->isAutoReply) {
                $this->assertStoredAndDecodedSenderMatch($message, $parsedMessage);
            }

            $parsedMessage = $this->appendPdfText($message, $parsedMessage);
            $parsedMessage = $this->appendOcrText($message, $parsedMessage);
            $pipeline = ($this->pipelineFactory)();

            if (! $pipeline instanceof Pipeline) {
                throw new RuntimeException('The parser pipeline factory returned an invalid pipeline.');
            }

            try {
                $outcome = $pipeline->parseAll($parsedMessage);
            } catch (Throwable $failure) {
                throw new InboundMessageProcessingFailure(
                    'The email could not be parsed. Check the parser settings, then reprocess it.',
                    InboundMessageProcessingFailure::CONTEXT_PIPELINE_PARSE,
                    $failure
                );
            }

            // ADR 0029: a reply to one of our confirmation emails changes that draft instead of adding new ones.
            if ($this->replies !== null && ! $message->isAutoReply) {
                try {
                    $note = $this->replies->handle($message->id, $parsedMessage, $outcome);
                } catch (Throwable $failure) {
                    throw new InboundMessageProcessingFailure(
                        'This reply to a confirmation email could not be applied. Reprocess the message, and contact support if this continues.',
                        InboundMessageProcessingFailure::CONTEXT_REPLY_WITH_CHANGES,
                        $failure
                    );
                }
                if ($note !== null) {
                    $this->candidates->discardDraftCandidatesForMessage($message->id, $this->timestamp());
                    $this->requireTransition(
                        $this->messages->markParsed($message->id, $parsedMessage->getBody(), $this->timestamp(), $note),
                        InboundMessageRecord::STATUS_PARSED
                    );

                    return JobStepResult::continueAt($checkpoint);
                }
            }

            if ($this->senderLearning !== null && ! $message->isAutoReply && $outcome->getCandidates() !== []) {
                try {
                    $this->learnUnknownSender($parsedMessage, $outcome);
                } catch (Throwable $failure) {
                    throw new InboundMessageProcessingFailure(
                        'The sender could not be learned safely. Reprocess the message, and contact support if this continues.',
                        InboundMessageProcessingFailure::CONTEXT_SENDER_LEARNING,
                        $failure
                    );
                }
            }

            try {
                $this->candidates->replaceDraftCandidatesForMessage(
                    $message->id,
                    $outcome,
                    $this->timestamp()
                );
            } catch (Throwable $failure) {
                throw new InboundMessageProcessingFailure(
                    'The parsed event details could not be saved. Reprocess the message, and contact support if this continues.',
                    InboundMessageProcessingFailure::CONTEXT_CANDIDATE_STORAGE,
                    $failure
                );
            }

            if ($message->isAutoReply && $outcome->getCandidates() === []) {
                $reason = 'This automated or mailing-list message did not contain an event to review.';
                $warning = $this->parserWarning($outcome);
                if ($warning !== null) {
                    $reason .= ' ' . $warning;
                }
                $this->requireTransition(
                    $this->messages->markIgnored(
                        $message->id,
                        $reason,
                        $this->timestamp()
                    ),
                    InboundMessageRecord::STATUS_IGNORED
                );
            } else {
                $this->requireTransition(
                    $this->messages->markParsed(
                        $message->id,
                        $parsedMessage->getBody(),
                        $this->timestamp(),
                        $this->parserWarning($outcome)
                    ),
                    InboundMessageRecord::STATUS_PARSED
                );
            }
        } catch (InboundMessageProcessingFailure $failure) {
            $this->logFailure(
                $message->id,
                $failure->diagnosticContext,
                $failure->getPrevious() ?? $failure
            );
            $this->markFailed($message, $failure->operatorMessage);
        } catch (Throwable $failure) {
            $this->logFailure(
                $message->id,
                InboundMessageProcessingFailure::CONTEXT_PROCESSING,
                $failure
            );
            $this->markFailed(
                $message,
                'An unexpected processing error occurred. Reprocess the message, and contact support if this continues.'
            );
        }

        return JobStepResult::continueAt($checkpoint);
    }

    private function parserWarning(ParseOutcome $outcome): ?string
    {
        foreach ($outcome->getNotes() as $note) {
            if (preg_match('/\Apossible_missed_event_after_skipped_section:\s*([1-9]\d*)\z/D', $note, $matches) === 1) {
                return 'Parser warning: ' . $matches[1]
                    . ' possible event notice(s) may have been missed after a private section. '
                    . 'Check the original email; skipped text is not shown.';
            }
        }

        return null;
    }

    private function learnUnknownSender(
        Message $parsedMessage,
        ParseOutcome $outcome
    ): void {
        $this->senderLearning->learnUnknownSender($parsedMessage, $outcome);
    }

    private function assertStoredAndDecodedSenderMatch(
        InboundMessageProcessingRecord $message,
        Message $parsedMessage
    ): void
    {
        try {
            $storedSender = EmailAddress::normalize((string) $message->senderEmail);
            $decodedSender = EmailAddress::normalize($parsedMessage->getSenderEmail());

            if ($storedSender === $decodedSender) {
                return;
            }
        } catch (Throwable $failure) {
            throw new InboundMessageProcessingFailure(
                'The sender could not be learned safely. Reprocess the message after checking its sender.',
                InboundMessageProcessingFailure::CONTEXT_SENDER_LEARNING,
                $failure
            );
        }

        throw new InboundMessageProcessingFailure(
            'The sender could not be learned safely. Reprocess the message after checking its sender.',
            InboundMessageProcessingFailure::CONTEXT_SENDER_LEARNING,
            new RuntimeException('The stored sender and decoded From address do not agree.')
        );
    }

    private function nextMessage(): ?InboundMessageProcessingRecord
    {
        if ($this->prioritizedMessageIds === []) {
            return $this->messages->findNextForProcessing($this->staleBefore());
        }

        while ($this->nextPrioritizedMessage < count($this->prioritizedMessageIds)) {
            $messageId = $this->prioritizedMessageIds[$this->nextPrioritizedMessage];
            ++$this->nextPrioritizedMessage;
            $message = $this->messages->findForProcessingById($messageId);

            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /** A PDF poster is parsed like text pasted into the email; enrichment failures leave the message as it was. */
    private function appendPdfText(
        InboundMessageProcessingRecord $message,
        Message $parsedMessage
    ): Message {
        if ($this->pdfTextEnrichment === null) {
            return $parsedMessage;
        }

        try {
            return $this->pdfTextEnrichment->enrich($message->id, $parsedMessage)->message;
        } catch (Throwable $failure) {
            $this->logFailure(
                $message->id,
                InboundMessageProcessingFailure::CONTEXT_PDF_EXTRACTION,
                $failure
            );

            return $parsedMessage;
        }
    }

    /** Optional poster OCR: it only adds text, so a failure leaves the message as it was. */
    private function appendOcrText(
        InboundMessageProcessingRecord $message,
        Message $parsedMessage
    ): Message {
        if ($this->ocrTextEnrichment === null) {
            return $parsedMessage;
        }

        try {
            return $this->ocrTextEnrichment->enrich($message->id, $parsedMessage)->message;
        } catch (Throwable $failure) {
            $this->logFailure(
                $message->id,
                InboundMessageProcessingFailure::CONTEXT_OCR_EXTRACTION,
                $failure
            );

            return $parsedMessage;
        }
    }

    private function senderIsBlocked(InboundMessageProcessingRecord $message): bool
    {
        $email = trim((string) $message->senderEmail);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return $this->directoryLookup->lookupSender($email)->trust === SenderTrust::BLOCKED;
    }

    private function readRawMessage(InboundMessageProcessingRecord $message): string
    {
        if ($message->rawPath === null || trim($message->rawPath) === '') {
            throw new InboundMessageProcessingFailure(
                'The saved email file is missing. Restore the original message, then reprocess it.',
                InboundMessageProcessingFailure::CONTEXT_RAW_MESSAGE_STORAGE
            );
        }

        try {
            $rawMessage = $this->storage->readRawMessage($message->rawPath);
        } catch (Throwable $failure) {
            throw new InboundMessageProcessingFailure(
                'The saved email file is missing or cannot be read. Restore it, then reprocess the message.',
                InboundMessageProcessingFailure::CONTEXT_RAW_MESSAGE_STORAGE,
                $failure
            );
        }

        if (trim($rawMessage) === '') {
            throw new InboundMessageProcessingFailure(
                'The saved email is empty. Restore the original message, then reprocess it.',
                InboundMessageProcessingFailure::CONTEXT_RAW_MESSAGE_STORAGE
            );
        }

        return $rawMessage;
    }

    private function logFailure(int $messageId, string $context, Throwable $failure): void
    {
        ($this->failureLogger)($messageId, $context, get_class($failure));
    }

    private function markFailed(InboundMessageProcessingRecord $message, string $reason): void
    {
        $this->requireTransition(
            $this->messages->markFailed($message->id, $reason, $this->timestamp()),
            InboundMessageRecord::STATUS_FAILED
        );
    }

    private function requireTransition(bool $changed, string $status): void
    {
        if (! $changed) {
            throw new RuntimeException('The inbound message could not be moved to the ' . $status . ' state.');
        }
    }

    private function staleBefore(): string
    {
        return $this->clock
            ->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('-' . self::STALE_CLAIM_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
    }

    private function timestamp(): string
    {
        return $this->clock
            ->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }
}
