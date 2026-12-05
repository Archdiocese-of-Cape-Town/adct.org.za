<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail;

use DateTimeImmutable;

interface MailQueueRepositoryInterface
{
    public function enqueue(
        OutboundEmail $email,
        MailQueueStatus $initialStatus,
        DateTimeImmutable $now
    ): MailQueueEnqueueResult;

    public function findByRecipientAndGroupKey(string $recipient, string $groupKey): ?MailQueueRecord;

    /**
     * Returns at most two rows, which is enough to distinguish no match, one match, or a conflict.
     *
     * @return list<MailQueueRecord>
     */
    public function findAllByGroupKey(string $groupKey): array;

    public function findNextDue(DateTimeImmutable $now): ?MailQueueRecord;

    public function findExpiredClaim(DateTimeImmutable $cutoff): ?MailQueueRecord;

    /**
     * Reserve one queued row under the hourly cap (GET_LOCK, then a status check-and-set).
     *
     * @return MailQueueRecord|MailQueueDispatchStatus The claimed row, or CAP_REACHED, LOCK_BUSY or CLAIM_LOST.
     */
    public function claim(
        int $id,
        DateTimeImmutable $now,
        int $hourlyCap,
        int $windowSeconds
    ): MailQueueRecord|MailQueueDispatchStatus;

    public function markSent(MailQueueRecord $claim, DateTimeImmutable $sentAt): bool;

    public function markDeliveryFailure(
        MailQueueRecord $claim,
        DateTimeImmutable $failedAt,
        ?DateTimeImmutable $retryAt,
        string $errorCode
    ): bool;

    public function markSuppressed(MailQueueRecord $queued, DateTimeImmutable $suppressedAt): bool;

    public function markInterrupted(
        MailQueueRecord $claim,
        DateTimeImmutable $recoveredAt,
        ?DateTimeImmutable $retryAt
    ): bool;

    public function stats(DateTimeImmutable $now, int $windowSeconds): MailQueueStats;

    public function pruneSentBefore(DateTimeImmutable $cutoff, int $limit): int;
}
