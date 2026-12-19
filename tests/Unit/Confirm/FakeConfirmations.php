<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ConfirmationBatch;
use ADCT\ParishIntake\Confirm\ConfirmationRepository;
use ADCT\ParishIntake\Confirm\ConfirmationResult;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/** The confirmation repository in memory: pending batches, recorded outcomes and resend claims. */
final class FakeConfirmations extends ConfirmationRepository
{
    /** @var array<int, ConfirmationResult> */
    public array $recorded = [];

    /** @var list<array{int, int, string, bool, int}> candidate, user, actor, reviewer, cooldown seconds */
    public array $claims = [];

    public ?Throwable $refuseWith = null;

    public ?DateTimeImmutable $history = null;

    public ?ConfirmationBatch $resendBatch = null;

    /** @param list<ConfirmationBatch> $pending */
    public function __construct(public array $pending = [], public bool $failNextRecord = false)
    {
    }

    public function nextPending(): ?ConfirmationBatch
    {
        return array_shift($this->pending);
    }

    public function recordResult(int $messageId, ConfirmationResult $result, DateTimeImmutable $recordedAt): void
    {
        if ($this->failNextRecord) {
            $this->failNextRecord = false;
            throw new RuntimeException('Simulated inbound marker write failure.');
        }
        $this->recorded[$messageId] = $result;
    }

    public function claimResend(
        int $candidateId,
        int $userId,
        string $actor,
        bool $reviewer,
        DateTimeImmutable $requestedAt,
        int $cooldownSeconds
    ): ConfirmationBatch {
        $this->claims[] = [$candidateId, $userId, $actor, $reviewer, $cooldownSeconds];
        if ($this->refuseWith !== null) {
            throw $this->refuseWith;
        }

        return $this->resendBatch ?? ConfirmDoubles::batch(senderEmail: 'parish@example.test');
    }

    /** @var list<array{int, ?int, ?string}> message, candidate, thread target */
    public array $draftCalls = [];

    /** @var array<int, ConfirmationBatch> by message ID */
    public array $drafts = [];

    public function draftBatch(int $messageId, ?int $candidateId = null, ?string $threadTo = null): ?ConfirmationBatch
    {
        $this->draftCalls[] = [$messageId, $candidateId, $threadTo];
        $batch = $this->drafts[$messageId] ?? null;

        return $batch === null ? null : ConfirmDoubles::batch($batch->candidates, $messageId, $batch->senderEmail, originalMessageId: $threadTo ?? $batch->originalMessageId, partial: $candidateId !== null);
    }

    public function lastResentAt(int $candidateId): ?DateTimeImmutable
    {
        return $this->history;
    }
}
