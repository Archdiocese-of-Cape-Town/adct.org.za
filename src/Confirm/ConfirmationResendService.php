<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepositoryInterface;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

/**
 * Re-sends a candidate's confirmation at a reviewer's request (#176): rendered from the candidate's current
 * fields, under a fresh group key with fresh tokens, through the queue (ADR 0011). The hourly cooldown is
 * enforced by the booking transaction that writes the audit row, not here.
 */
final class ConfirmationResendService
{
    public const COOLDOWN_SECONDS = 3600;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly MailerInterface $mailer,
        private readonly ConfirmationComposer $composer,
        private readonly MailQueueRepositoryInterface $queue,
        private readonly ConfirmationRepository $repository
    ) {
    }

    /**
     * @param bool $reviewer whether the actor reviews everything, or is a dean scoped to their deaneries
     * @throws ResendCooldown inside the cooldown
     * @throws DomainException when the candidate cannot be resent (out of scope, unsaved, no safe recipient)
     */
    public function resend(int $candidateId, int $userId, string $actor, bool $reviewer): ConfirmationResendResult
    {
        $requestedAt = $this->clock->now();
        $batch = $this->repository->claimResend($candidateId, $userId, $actor, $reviewer, $requestedAt, self::COOLDOWN_SECONDS);
        if ($batch->candidates === []) {
            throw new DomainException('This candidate has no confirmation email to resend.');
        }
        $recipient = $this->composer->recipient($batch)
            ?? throw new DomainException('This candidate has no safe email address to resend a confirmation to.');
        // A fresh key per press: the queue would drop a reused one as a duplicate.
        $email = $this->composer->compose($batch, $recipient, 'confirmation-resend:' . $candidateId . ':' . $requestedAt->format('YmdHis'));
        $result = $this->mailer->enqueue($email);
        $queued = $result->duplicate ? null : $this->queue->findByRecipientAndGroupKey($recipient, (string) $email->groupKey);
        if ($queued === null || $queued->id !== $result->id) {
            throw new RuntimeException('The newly queued confirmation resend could not be verified.');
        }

        return new ConfirmationResendResult(
            ConfirmationOutcome::fromQueueStatus($queued->status),
            $recipient,
            $queued->id,
            $requestedAt,
            $requestedAt->modify('+' . self::COOLDOWN_SECONDS . ' seconds')
        );
    }

    /** The injected clock, so the screen greys the button against the same time the cooldown uses. */
    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function lastResentAt(int $candidateId): ?DateTimeImmutable
    {
        return $this->repository->lastResentAt($candidateId);
    }
}
