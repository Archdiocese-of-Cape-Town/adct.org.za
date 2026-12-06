<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepositoryInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Queues exactly one confirmation email per parsed inbound message, idempotent on the group key
 * `confirmation:<message>`: a retry (say after the outcome failed to record) finds the queued email and
 * reports it, and a retry that would now send something different or to someone else is a conflict.
 */
final class ConfirmationPreviewJob extends Job
{
    public const DEFAULT_INTERVAL_SECONDS = 600;

    public function __construct(
        private readonly ConfirmationRepository $repository,
        private readonly ConfirmationComposer $composer,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepositoryInterface $queue,
        private readonly ClockInterface $clock
    ) {
        parent::__construct('queue_confirmation_previews', 'Queue event confirmation previews', self::DEFAULT_INTERVAL_SECONDS);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $batch = $this->repository->nextPending();
        if ($batch === null) {
            return null;
        }
        $result = $batch->emptyReason === ConfirmationReason::RAW_MESSAGE_UNAVAILABLE
            ? new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::RAW_MESSAGE_UNAVAILABLE)
            : $this->enqueuePreview($batch);
        $this->repository->recordResult($batch->messageId, $result, $this->clock->now());

        return JobStepResult::continueAt(null);
    }

    public function enqueuePreview(ConfirmationBatch $batch): ConfirmationResult
    {
        try {
            return $this->queuePreview($batch, 'confirmation:' . $batch->messageId);
        } catch (UnexpectedValueException) {
            return new ConfirmationResult(ConfirmationOutcome::FAILED, ConfirmationReason::QUEUE_CONFLICT);
        }
    }

    /** @throws UnexpectedValueException when the group key already holds a different email */
    private function queuePreview(ConfirmationBatch $batch, string $groupKey): ConfirmationResult
    {
        // An email already queued wins over any suppression rule that has since changed.
        if (($existing = $this->existing($groupKey)) !== null) {
            return $this->fromExisting($batch, $existing);
        }
        $reason = match (true) {
            $batch->candidates === [] => $batch->emptyReason ?? ConfirmationReason::NO_CANDIDATES,
            $batch->senderTrust === SenderTrust::BLOCKED => ConfirmationReason::BLOCKED_SENDER,
            $batch->automatedOrList => ConfirmationReason::AUTOMATED_OR_LIST,
            default => null,
        };
        $recipient = $reason === null ? $this->composer->recipient($batch) : null;
        if ($recipient === null) {
            return new ConfirmationResult(ConfirmationOutcome::SUPPRESSED, $reason ?? ConfirmationReason::NO_SAFE_RECIPIENT);
        }
        if (($existing = $this->existing($groupKey)) !== null) {
            return $this->fromExisting($batch, $existing);
        }
        $email = $this->composer->compose($batch, $recipient, $groupKey);
        try {
            $queued = $this->mailer->enqueue($email);
        } catch (Throwable $failure) {
            // A concurrent worker may have queued it first; only then is the failure not ours to report.
            try {
                $existing = $this->existing($groupKey);
            } catch (UnexpectedValueException $conflict) {
                throw $conflict;
            } catch (Throwable $lookupFailure) {
                throw new RuntimeException('The confirmation email queue outcome could not be recovered; the job will retry.', 0, $lookupFailure);
            }

            return $this->fromExisting($batch, $existing ?? throw $failure);
        }
        $existing = $this->existing($groupKey);
        if ($existing === null || (! $queued->duplicate && $existing->id !== $queued->id)) {
            throw new RuntimeException('The queued confirmation email could not be verified.');
        }

        return $this->fromExisting($batch, $existing);
    }

    private function existing(string $groupKey): ?MailQueueRecord
    {
        $records = $this->queue->findAllByGroupKey($groupKey);
        if (count($records) > 1) {
            throw new UnexpectedValueException('More than one confirmation queue item uses this inbound message key.');
        }

        return $records[0] ?? null;
    }

    private function fromExisting(ConfirmationBatch $batch, MailQueueRecord $existing): ConfirmationResult
    {
        // The fingerprint covers the recipient, so this also refuses an email bound to someone else.
        $recipient = $this->composer->potentialRecipient($batch);
        $stored = $existing->email->payloadFingerprint;
        if ($recipient === null || $stored === null || ! hash_equals($this->composer->fingerprint($batch, $recipient), $stored)) {
            throw new UnexpectedValueException('The confirmation queue key already holds a different email.');
        }

        return ConfirmationResult::fromQueue($existing);
    }
}
