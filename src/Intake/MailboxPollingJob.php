<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\InspectedInboundMail;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\MessageIdentifier;
use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Core\Ingestion\RawEmailAttachment;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\Imap\AuthenticationFailed;
use ADCT\ParishIntake\Intake\Imap\ConnectionFailed;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria;
use ADCT\ParishIntake\Intake\Imap\MessageTooLarge;
use ADCT\ParishIntake\Intake\Imap\Timeout;
use ADCT\ParishIntake\Intake\Imap\TlsFailed;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Polls each active mailbox one message per step: stores it, moves it to Processed and advances the
 * UID checkpoint. A message that cannot be fetched or parsed is retried, then moved to Failed; that
 * does not count against the source. Connection, storage, database and folder failures do.
 */
final class MailboxPollingJob extends Job
{
    public const DEFAULT_INTERVAL_SECONDS = 600;
    public const TOO_LARGE_FOLDER = 'Too large';
    public const FAILED_FOLDER = 'Failed';
    /** A message whose read fails this many times is moved to FAILED_FOLDER instead of being retried. */
    public const MAX_MESSAGE_ATTEMPTS = 3;
    private const INTERRUPTED = 'Processing stopped before it finished';
    public const FAILURE_RETRY_BASE_MINUTES = 10;
    public const FAILURE_RETRY_MAX_MINUTES = 360;

    /** @var Closure(MailboxSettings): string */
    private Closure $passwordResolver;

    /** @var Closure(MailboxSettings, string): MailboxInterface */
    private Closure $mailboxFactory;

    /** @var array<string, list<int>> */
    private array $searchedUids = [];

    /** @var array<string, true> */
    private array $attemptedUids = [];

    /** @var array<string, list<int>> */
    private array $failedUids = [];

    /** @var array<int, true> */
    private array $sourcesWithFailures = [];

    /** @var array<int, true> */
    private array $dueSources = [];

    /** @var array<int, true> */
    private array $notDueSources = [];

    /** @var array<int, true> */
    private array $stoppedSources = [];

    /** @var array<int, true> */
    private array $checkedSources = [];

    /** @var list<int>|null The active mailbox sources this run last saw; null until it has listed them. */
    private ?array $activeSources = null;

    /** A person asked for this run, so a healthy mailbox is checked before its interval has passed. */
    private bool $manualRun = false;

    /** @var array<int, MailboxCheckpoint|null> */
    private array $runCheckpoints = [];

    /**
     * @param callable(MailboxSettings): string $passwordResolver
     * @param callable(MailboxSettings, string): MailboxInterface $mailboxFactory
     */
    public function __construct(
        private MailboxRepository $mailboxes,
        private InboundMessageStore $messages,
        private ProcessedMailboxMessageStore $processedMessages,
        private PrivateStorage $storage,
        private SourceHealthRecorder $healthRecorder,
        private RawMessageInspector $inspector,
        private AttachmentStoragePolicy $attachmentPolicy,
        private MessageContentHasher $contentHasher,
        private ClockInterface $clock,
        callable $passwordResolver,
        callable $mailboxFactory
    ) {
        parent::__construct('poll_mailboxes', 'Poll intake mailboxes', self::DEFAULT_INTERVAL_SECONDS);
        $this->passwordResolver = Closure::fromCallable($passwordResolver);
        $this->mailboxFactory = Closure::fromCallable($mailboxFactory);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $mailboxes = $this->mailboxes->findActiveMailboxes();
        $this->activeSources = [];

        if ($mailboxes === []) {
            return null;
        }

        $mailboxesBySource = [];

        foreach ($mailboxes as $settings) {
            if (! $settings instanceof MailboxSettings || $settings->sourceId < 1) {
                throw new RuntimeException('The active mailbox list contains invalid settings.');
            }

            if (isset($mailboxesBySource[$settings->sourceId])) {
                throw new RuntimeException('The active mailbox list contains a duplicate source.');
            }

            $mailboxesBySource[$settings->sourceId] = $settings;
        }

        $sourceIds = array_keys($mailboxesBySource);
        sort($sourceIds, SORT_NUMERIC);
        $this->activeSources = $sourceIds;
        $cursor = MailboxPollingCursor::fromJson($checkpoint);
        $sourceId = $cursor->nextSourceId($sourceIds);

        if ($sourceId === null) {
            return JobStepResult::completeAt($cursor->finishSweep()->toJson());
        }

        $didWork = $this->pollMailbox($mailboxesBySource[$sourceId]);

        if ($didWork) {
            return JobStepResult::continueAt($cursor->afterWork($sourceId)->toJson());
        }

        $cursor = $cursor->afterIdleCheck($sourceId);

        if ($cursor->hasVisitedAll($sourceIds)) {
            return JobStepResult::completeAt($cursor->finishSweep()->toJson());
        }

        return JobStepResult::continueAt($cursor->toJson());
    }

    public function beginRun(): void
    {
        $this->searchedUids = [];
        $this->attemptedUids = [];
        $this->failedUids = [];
        $this->sourcesWithFailures = [];
        $this->dueSources = [];
        $this->notDueSources = [];
        $this->stoppedSources = [];
        $this->checkedSources = [];
        $this->activeSources = null;
        $this->manualRun = false;
        $this->runCheckpoints = [];
    }

    public function beginManualRun(): void
    {
        $this->beginRun();
        $this->manualRun = true;
    }

    /** What this run did with each mailbox, so one that contacted none is not reported as a check; null if it never listed them. */
    public function report(): ?MailboxCheckReport
    {
        if ($this->activeSources === null) {
            return null;
        }

        $sources = array_flip($this->activeSources);
        $failed = array_intersect_key($sources, $this->sourcesWithFailures);
        $checked = array_diff_key(array_intersect_key($sources, $this->checkedSources), $failed);
        $waiting = array_intersect_key($sources, $this->notDueSources);
        $active = count($sources);

        return new MailboxCheckReport(
            count($checked),
            count($failed),
            count($waiting),
            $active - count($checked) - count($failed) - count($waiting),
            max(0, count($this->mailboxes->findAllMailboxes()) - $active)
        );
    }

    private function pollMailbox(MailboxSettings $settings): bool
    {
        if (
            isset($this->stoppedSources[$settings->sourceId])
            || isset($this->notDueSources[$settings->sourceId])
        ) {
            return false;
        }

        if (! isset($this->dueSources[$settings->sourceId])) {
            try {
                $mailboxIsDue = $this->isMailboxDue($settings);
            } catch (Throwable $failure) {
                $this->stoppedSources[$settings->sourceId] = true;
                $this->recordFailure($settings->sourceId, null, $failure);

                return false;
            }

            if (! $mailboxIsDue) {
                $this->notDueSources[$settings->sourceId] = true;

                return false;
            }

            $this->dueSources[$settings->sourceId] = true;
        }

        $mailbox = null;
        $failure = null;
        $messageFailure = null;
        $messageUid = null;
        $beforeAttempt = null;
        $didWork = false;
        $checkedWithoutWork = false;
        $itemAt = null;
        $uidValidity = null;

        try {
            $password = ($this->passwordResolver)($settings);

            if (! is_string($password) || trim($password) === '') {
                throw new RuntimeException('No mailbox password is configured.');
            }

            $mailbox = ($this->mailboxFactory)($settings, $password);

            if (! $mailbox instanceof MailboxInterface) {
                throw new RuntimeException('The mailbox factory returned an invalid adapter.');
            }

            $uidValidity = $mailbox->uidValidity();
            $savedCheckpoint = $this->findCheckpointForRun($settings->sourceId);
            $mailboxCheckpoint = $savedCheckpoint === null
                ? new MailboxCheckpoint($uidValidity, 0)
                : $savedCheckpoint->forUidValidity($uidValidity);

            if (
                $savedCheckpoint === null
                || $savedCheckpoint->uidValidity !== $mailboxCheckpoint->uidValidity
            ) {
                $this->saveCheckpoint($settings->sourceId, $mailboxCheckpoint);
            }

            if ($mailboxCheckpoint->scanComplete) {
                $mailboxCheckpoint = $mailboxCheckpoint->beginScan();
                $this->saveCheckpoint($settings->sourceId, $mailboxCheckpoint);
            }

            $uid = $this->nextUnattemptedUid($settings, $mailbox, $mailboxCheckpoint);

            if ($uid === null) {
                $checkedWithoutWork = true;

                if (($this->failedUids[$this->mailboxKey($settings->sourceId, $mailboxCheckpoint->uidValidity)] ?? []) === []) {
                    $this->saveCheckpoint($settings->sourceId, $this->currentCheckpoint($settings->sourceId)->completeScan());
                }

                $this->stoppedSources[$settings->sourceId] = true;
            } else {
                $messageUid = $uid;
                $didWork = true;
                $current = $this->currentCheckpoint($settings->sourceId);
                $beforeAttempt = $current;
                $quarantine = $current->failedAttempts($uid) >= self::MAX_MESSAGE_ATTEMPTS;

                if (! $quarantine) {
                    // Counted before the read, so a fatal error mid-message still counts as an attempt.
                    $this->saveCheckpoint($settings->sourceId, $current->withAttemptStarted($uid, self::INTERRUPTED));
                }

                try {
                    $itemAt = $quarantine
                        ? $this->quarantineMessage($settings, $mailbox, $uidValidity, $uid)
                        : $this->processMessage($settings, $mailbox, $mailboxCheckpoint, $uidValidity, $uid);
                } catch (UnreadableMessage $unreadable) {
                    $messageFailure = $unreadable->cause();

                    if ($this->isConnectionFailure($messageFailure)) {
                        $failure = $messageFailure;
                    }
                } catch (Throwable $caughtFailure) {
                    $failure = $caughtFailure;
                }
            }
        } catch (Throwable $caughtFailure) {
            $failure ??= $caughtFailure;
        } finally {
            if ($mailbox instanceof MailboxInterface) {
                try {
                    $mailbox->close();
                } catch (Throwable $closeFailure) {
                    $failure ??= $closeFailure;
                }
            }
        }

        if ($messageUid !== null && $uidValidity !== null && ($messageFailure !== null || $failure !== null)) {
            $this->rememberFailedUid($settings->sourceId, $uidValidity, $messageUid);

            try {
                $checkpoint = $this->currentCheckpoint($settings->sourceId);
                $this->saveCheckpoint(
                    $settings->sourceId,
                    $messageFailure !== null
                        ? $checkpoint->withFailureReason($messageUid, $this->shortClassName($messageFailure))
                        // Not the message's fault: the attempt counted before the read is undone.
                        : $checkpoint->withFailureFrom($messageUid, $beforeAttempt ?? $checkpoint)
                );
            } catch (Throwable $saveFailure) {
                $failure ??= $saveFailure;
            }
        }

        if ($failure === null) {
            $this->checkedSources[$settings->sourceId] = true;

            if ($messageFailure !== null) {
                // An unreadable message neither clears nor adds to the source's failure streak.
                $this->healthRecorder->recordChecked($settings->sourceId);
            } elseif ($didWork || $checkedWithoutWork) {
                $this->recordSuccessfulPoll($settings->sourceId, $itemAt);
            }

            return $didWork;
        }

        // Later messages are still tried after a storage or folder failure; not after a lost connection.
        if ($messageUid === null || $this->isConnectionFailure($failure)) {
            $this->stoppedSources[$settings->sourceId] = true;
        }

        $this->recordFailure($settings->sourceId, $messageUid, $failure);

        return $didWork;
    }

    private function isMailboxDue(MailboxSettings $settings): bool
    {
        if ($settings->lastCheckedAt === null) {
            return true;
        }

        $lastCheckedAt = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $settings->lastCheckedAt,
            new DateTimeZone('UTC')
        );
        $dateErrors = DateTimeImmutable::getLastErrors();

        if (
            $lastCheckedAt === false
            || (
                $dateErrors !== false
                && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)
            )
            || $lastCheckedAt->format('Y-m-d H:i:s') !== $settings->lastCheckedAt
        ) {
            throw new RuntimeException('The source last-checked timestamp is invalid.');
        }

        if ($settings->consecutiveFailures === 0) {
            if ($this->manualRun) {
                return true;
            }

            $checkpoint = $this->findCheckpointForRun($settings->sourceId);

            if ($checkpoint !== null && ! $checkpoint->scanComplete) {
                return true;
            }

            $delayMinutes = $settings->pollIntervalMinutes;
        } else {
            $delayMinutes = $this->retryDelayMinutes($settings->consecutiveFailures);
        }

        $elapsedSeconds = $this->clock->now()->getTimestamp() - $lastCheckedAt->getTimestamp();

        return $elapsedSeconds >= $delayMinutes * 60;
    }

    private function retryDelayMinutes(int $consecutiveFailures): int
    {
        $delayMinutes = self::FAILURE_RETRY_BASE_MINUTES;

        for (
            $failure = 1;
            $failure < $consecutiveFailures && $delayMinutes < self::FAILURE_RETRY_MAX_MINUTES;
            ++$failure
        ) {
            $delayMinutes = min(self::FAILURE_RETRY_MAX_MINUTES, $delayMinutes * 2);
        }

        return $delayMinutes;
    }

    private function nextUnattemptedUid(
        MailboxSettings $settings,
        MailboxInterface $mailbox,
        MailboxCheckpoint $checkpoint
    ): ?int {
        $key = $this->mailboxKey($settings->sourceId, $checkpoint->uidValidity);

        if (! array_key_exists($key, $this->searchedUids)) {
            $uids = $mailbox->search(MailboxSearchCriteria::afterUid($checkpoint->lastUid));
            sort($uids, SORT_NUMERIC);
            $this->searchedUids[$key] = array_values(array_unique($uids));
        }

        foreach ($this->searchedUids[$key] as $uid) {
            if (! is_int($uid) || $uid < 1 || $uid > MailboxCheckpoint::MAX_UID) {
                throw new RuntimeException('The mailbox returned an invalid message UID.');
            }

            if (! isset($this->attemptedUids[$this->uidKey($settings->sourceId, $checkpoint->uidValidity, $uid)])) {
                return $uid;
            }
        }

        return null;
    }

    private function processMessage(
        MailboxSettings $settings,
        MailboxInterface $mailbox,
        MailboxCheckpoint $checkpoint,
        int $uidValidity,
        int $uid
    ): ?DateTimeImmutable {
        $uidKey = $this->uidKey($settings->sourceId, $uidValidity, $uid);
        $this->attemptedUids[$uidKey] = true;

        $tooLarge = null;

        try {
            $rawMessage = $mailbox->fetch($uid);
        } catch (MessageTooLarge $caught) {
            $tooLarge = $caught;
        } catch (Throwable $fetchFailure) {
            throw new UnreadableMessage($fetchFailure);
        }

        if ($tooLarge !== null) {
            $record = new InboundMessageRecord(
                $settings->sourceId,
                MessageIdentifier::fromMessageId(null, $uidValidity, $uid),
                null,
                null,
                null,
                'Oversized message',
                $this->clock->now(),
                null,
                [],
                InboundMessageRecord::STATUS_SKIPPED,
                sprintf(
                    'Message size %d bytes exceeds the configured limit of %d bytes.',
                    $tooLarge->sizeBytes,
                    $tooLarge->maxBytes
                )
            );
            $this->messages->store($record, $this->timestamp());

            if ($tooLarge->connectionUsable) {
                $mailbox->ensureFolder(self::TOO_LARGE_FOLDER);
                $mailbox->move($uid, self::TOO_LARGE_FOLDER);
            } else {
                $this->moveOversizedOnFreshConnection($settings, $uidValidity, $uid);
            }

            $this->advanceCheckpoint($settings->sourceId, $checkpoint, $uid);

            return $this->clock->now();
        }

        try {
            $inspected = $this->inspector->inspect($rawMessage->raw, $rawMessage->internalDate);
            $preparedAttachments = array_map(
                fn (RawEmailAttachment $attachment): PreparedEmailAttachment =>
                    $this->attachmentPolicy->prepare($attachment),
                $inspected->attachments
            );
            $attachmentHashes = array_map(
                static fn (PreparedEmailAttachment $attachment): string => $attachment->contentHash,
                $preparedAttachments
            );
            // The sender and the subject are part of the identity: another sender's identical message, or the
            // same poster and body under a new subject (a postponement), is still stored.
            $contentHash = $this->contentHasher->hash(
                $inspected->body,
                $attachmentHashes,
                $inspected->senderEmail ?? '',
                $inspected->subject
            );
            $externalId = MessageIdentifier::fromMessageId($inspected->messageId, $uidValidity, $uid);
        } catch (Throwable $parseFailure) {
            throw new UnreadableMessage($parseFailure);
        }

        if ($this->messages->findDuplicate($settings->sourceId, $externalId, $contentHash) !== null) {
            $mailbox->ensureFolder($settings->processedFolder);
            $this->moveToProcessedFolder($settings, $mailbox, $uid, $rawMessage->internalDate);
            $this->advanceCheckpoint($settings->sourceId, $checkpoint, $uid);

            return null;
        }

        // Same Message-ID, different content: store it as a new message.
        if ($this->messages->hasExternalId($settings->sourceId, $externalId)) {
            $externalId = MessageIdentifier::withContentHash($externalId, $contentHash);
        }

        return $this->storeAndMoveMessage(
            $settings,
            $mailbox,
            $checkpoint,
            $uidValidity,
            $uid,
            $rawMessage->raw,
            $rawMessage->internalDate,
            $inspected,
            $externalId,
            $contentHash,
            $preparedAttachments
        );
    }

    /**
     * @param list<PreparedEmailAttachment> $preparedAttachments
     */
    private function storeAndMoveMessage(
        MailboxSettings $settings,
        MailboxInterface $mailbox,
        MailboxCheckpoint $checkpoint,
        int $uidValidity,
        int $uid,
        string $raw,
        DateTimeImmutable $internalDate,
        InspectedInboundMail $inspected,
        string $externalId,
        string $contentHash,
        array $preparedAttachments
    ): ?DateTimeImmutable {
        $createdFiles = [];

        try {
            $rawPath = $this->storage->storeRawMessage($raw);
            $createdFiles[] = $rawPath;
            $attachments = [];

            foreach ($preparedAttachments as $prepared) {
                $storagePath = '';

                if ($prepared->status === AttachmentStoragePolicy::STATUS_PENDING) {
                    if ($prepared->extension === null) {
                        throw new RuntimeException('An allowed attachment has no storage extension.');
                    }

                    $storagePath = $this->storage->storeAttachment($prepared->content, $prepared->extension);
                    $createdFiles[] = $storagePath;
                }

                $attachments[] = new InboundAttachmentRecord(
                    $prepared->filename,
                    $prepared->mimeType,
                    $prepared->sizeBytes,
                    $storagePath,
                    $prepared->contentHash,
                    $prepared->status
                );
            }

            $record = new InboundMessageRecord(
                $settings->sourceId,
                $externalId,
                $contentHash,
                $inspected->senderEmail,
                $inspected->senderName,
                $inspected->subject,
                $inspected->receivedAt,
                $rawPath,
                $attachments,
                isAutoReply: $inspected->automationAssessment->blocksConfirmation(),
                authResults: $inspected->authenticationResults
            );
            $stored = $this->messages->store($record, $this->timestamp());

            if ($stored->duplicate) {
                $filesToDelete = $createdFiles;
                $createdFiles = [];
                $this->deleteCreatedFiles($filesToDelete);
            } else {
                $createdFiles = [];
            }

            $mailbox->ensureFolder($settings->processedFolder);
            $this->moveToProcessedFolder($settings, $mailbox, $uid, $internalDate);
            $this->advanceCheckpoint($settings->sourceId, $checkpoint, $uid);

            return $stored->duplicate ? null : $inspected->receivedAt;
        } catch (Throwable $failure) {
            try {
                $this->deleteCreatedFiles($createdFiles);
            } catch (Throwable $cleanupFailure) {
                throw new RuntimeException(
                    'Inbound message handling failed and its temporary files could not all be removed.',
                    0,
                    $failure
                );
            }

            throw $failure;
        }
    }

    /** Records a message that failed MAX_MESSAGE_ATTEMPTS reads and moves it to FAILED_FOLDER unread. */
    private function quarantineMessage(
        MailboxSettings $settings,
        MailboxInterface $mailbox,
        int $uidValidity,
        int $uid
    ): DateTimeImmutable {
        $this->attemptedUids[$this->uidKey($settings->sourceId, $uidValidity, $uid)] = true;
        $checkpoint = $this->currentCheckpoint($settings->sourceId);
        $this->messages->store(new InboundMessageRecord(
            $settings->sourceId,
            MessageIdentifier::fromMessageId(null, $uidValidity, $uid),
            null,
            null,
            null,
            'Unreadable message',
            $this->clock->now(),
            null,
            [],
            InboundMessageRecord::STATUS_SKIPPED,
            sprintf(
                'Message could not be read after %d attempts (last failure: %s). It was moved to the %s folder.',
                $checkpoint->failedAttempts($uid),
                $checkpoint->lastFailure($uid) ?? 'unknown',
                self::FAILED_FOLDER
            )
        ), $this->timestamp());
        $mailbox->ensureFolder(self::FAILED_FOLDER);
        $mailbox->move($uid, self::FAILED_FOLDER);
        $this->advanceCheckpoint($settings->sourceId, $checkpoint, $uid);

        return $this->clock->now();
    }

    private function moveToProcessedFolder(
        MailboxSettings $settings,
        MailboxInterface $mailbox,
        int $uid,
        DateTimeImmutable $internalDate
    ): void {
        $receipt = $mailbox->moveWithReceipt($uid, $settings->processedFolder);

        if ($receipt !== null) {
            $this->processedMessages->recordMoved(
                $settings,
                $receipt,
                $internalDate,
                $this->clock->now()
            );
        }
    }

    private function moveOversizedOnFreshConnection(
        MailboxSettings $settings,
        int $uidValidity,
        int $uid
    ): void
    {
        $password = ($this->passwordResolver)($settings);

        if (! is_string($password) || trim($password) === '') {
            throw new RuntimeException('No mailbox password is configured.');
        }

        $mailbox = ($this->mailboxFactory)($settings, $password);

        if (! $mailbox instanceof MailboxInterface) {
            throw new RuntimeException('The mailbox factory returned an invalid adapter.');
        }

        try {
            if ($mailbox->uidValidity() !== $uidValidity) {
                $this->stoppedSources[$settings->sourceId] = true;
                throw new RuntimeException(
                    'The mailbox UIDVALIDITY changed before the oversized message could be moved.'
                );
            }

            $mailbox->ensureFolder(self::TOO_LARGE_FOLDER);
            $mailbox->move($uid, self::TOO_LARGE_FOLDER);
        } finally {
            $mailbox->close();
        }
    }

    private function advanceCheckpoint(int $sourceId, MailboxCheckpoint $checkpoint, int $uid): void
    {
        $current = $this->currentCheckpoint($sourceId);

        if ($current->uidValidity !== $checkpoint->uidValidity) {
            $current = $checkpoint;
        }

        $current = $current->withoutFailure($uid);

        if (! $this->hasEarlierFailedUid($sourceId, $checkpoint->uidValidity, $uid)) {
            $current = $current->advanceTo($uid);
        }

        $this->saveCheckpoint($sourceId, $current);
    }

    /** The latest checkpoint saved or read this run. */
    private function currentCheckpoint(int $sourceId): MailboxCheckpoint
    {
        $checkpoint = $this->findCheckpointForRun($sourceId);

        if ($checkpoint === null) {
            throw new RuntimeException('The mailbox checkpoint is missing.');
        }

        return $checkpoint;
    }

    /** Failures of the connection itself count against the source; anything else against the message. */
    private function isConnectionFailure(Throwable $failure): bool
    {
        return $failure instanceof ConnectionFailed
            || $failure instanceof Timeout
            || $failure instanceof TlsFailed
            || $failure instanceof AuthenticationFailed;
    }

    private function shortClassName(Throwable $failure): string
    {
        $class = get_class($failure);
        $separator = strrpos($class, '\\');

        return $separator === false ? $class : substr($class, $separator + 1);
    }

    private function saveCheckpoint(int $sourceId, MailboxCheckpoint $checkpoint): void
    {
        $this->mailboxes->saveCheckpoint($sourceId, $checkpoint, $this->timestamp());
        $this->runCheckpoints[$sourceId] = $checkpoint;
    }

    private function findCheckpointForRun(int $sourceId): ?MailboxCheckpoint
    {
        if (! array_key_exists($sourceId, $this->runCheckpoints)) {
            $this->runCheckpoints[$sourceId] = $this->mailboxes->findCheckpoint($sourceId);
        }

        return $this->runCheckpoints[$sourceId];
    }

    private function hasEarlierFailedUid(int $sourceId, int $uidValidity, int $uid): bool
    {
        foreach ($this->failedUids[$this->mailboxKey($sourceId, $uidValidity)] ?? [] as $failedUid) {
            if ($failedUid < $uid) {
                return true;
            }
        }

        return false;
    }

    private function rememberFailedUid(int $sourceId, int $uidValidity, int $uid): void
    {
        $key = $this->mailboxKey($sourceId, $uidValidity);
        $this->failedUids[$key] ??= [];

        if (! in_array($uid, $this->failedUids[$key], true)) {
            $this->failedUids[$key][] = $uid;
        }
    }

    private function recordSuccessfulPoll(int $sourceId, ?DateTimeImmutable $itemAt): void
    {
        if (isset($this->sourcesWithFailures[$sourceId])) {
            $this->healthRecorder->recordChecked($sourceId);
        } else {
            $this->healthRecorder->recordSuccess($sourceId, $itemAt);
        }
    }

    private function recordFailure(int $sourceId, ?int $uid, Throwable $failure): void
    {
        if (isset($this->sourcesWithFailures[$sourceId])) {
            return;
        }

        $this->sourcesWithFailures[$sourceId] = true;
        $message = $uid === null
            ? 'Mailbox poll failed (' . get_class($failure) . ').'
            : 'Mailbox message UID ' . $uid . ' failed (' . get_class($failure) . ').';

        $this->healthRecorder->recordFailure($sourceId, $message);
    }

    /**
     * @param list<string> $paths
     */
    private function deleteCreatedFiles(array $paths): void
    {
        $cleanupFailure = null;

        foreach ($paths as $path) {
            try {
                $this->storage->delete($path);
            } catch (Throwable $failure) {
                $cleanupFailure ??= $failure;
            }
        }

        if ($cleanupFailure !== null) {
            throw new RuntimeException('One or more temporary inbound files could not be removed.', 0, $cleanupFailure);
        }
    }

    private function timestamp(): string
    {
        return $this->clock
            ->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function mailboxKey(int $sourceId, int $uidValidity): string
    {
        return $sourceId . ':' . $uidValidity;
    }

    private function uidKey(int $sourceId, int $uidValidity, int $uid): string
    {
        return $this->mailboxKey($sourceId, $uidValidity) . ':' . $uid;
    }
}
