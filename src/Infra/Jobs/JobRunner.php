<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

final class JobRunner
{
    /** The trigger of a run started by a person pressing Run now or Check now. */
    public const MANUAL = 'manual';
    public const DEFAULT_TIME_BUDGET_SECONDS = 60;
    public const DEFAULT_ITEM_BUDGET = 100;
    public const DEFAULT_LOCK_TTL_SECONDS = 180;

    public function __construct(
        private readonly JobLock $lock,
        private readonly JobStateStore $stateStore,
        private readonly ClockInterface $clock,
        private readonly int $timeBudgetSeconds = self::DEFAULT_TIME_BUDGET_SECONDS,
        private readonly int $itemBudget = self::DEFAULT_ITEM_BUDGET,
        private readonly int $lockTtlSeconds = self::DEFAULT_LOCK_TTL_SECONDS
    ) {
        if ($timeBudgetSeconds < 1 || $itemBudget < 1) {
            throw new InvalidArgumentException('Job time and item budgets must be positive.');
        }

        if ($lockTtlSeconds <= $timeBudgetSeconds) {
            throw new InvalidArgumentException('The lock expiry must exceed the job time budget.');
        }
    }

    public function run(
        Job $job,
        bool $force = false,
        ?int $timeBudgetSeconds = null,
        ?int $itemBudget = null,
        string $trigger = 'internal'
    ): JobRunResult {
        $jobId = $job->id();

        $timeBudgetSeconds = $timeBudgetSeconds ?? $this->timeBudgetSeconds;
        $itemBudget = $itemBudget ?? $this->itemBudget;

        if ($timeBudgetSeconds < 1 || $itemBudget < 1) {
            throw new InvalidArgumentException('Job time and item budgets must be positive.');
        }

        if ($timeBudgetSeconds >= $this->lockTtlSeconds) {
            throw new InvalidArgumentException('The lock expiry must exceed the job time budget.');
        }

        $lockToken = $this->lock->acquire($jobId, $this->clock->now(), $this->lockTtlSeconds);

        if ($lockToken === null) {
            return new JobRunResult(JobRunStatus::LOCKED, 0);
        }

        try {
            $trigger === self::MANUAL ? $job->beginManualRun() : $job->beginRun();

            $state = $this->stateStore->load($jobId);

            try {
                if (! $force && ! $job->isDue($this->clock->now(), $state)) {
                    return new JobRunResult(JobRunStatus::NOT_DUE, 0);
                }
            } catch (Throwable $failure) {
                $state = $state->withRunStarted($this->clock->now(), $trigger);

                return $this->recordFailure($jobId, $lockToken, $state, 0, $failure);
            }

            $startedAt = $this->clock->now();

            if (! $this->lock->isHeldBy($jobId, $lockToken, $startedAt)) {
                return new JobRunResult(JobRunStatus::LOCK_LOST, 0);
            }

            $state = $state->withRunStarted($startedAt, $trigger);
            $checkpoint = $state->checkpoint;
            $itemsProcessed = 0;
            $status = JobRunStatus::COMPLETED;

            try {
                $this->stateStore->save($jobId, $state);

                while (true) {
                    if ($itemsProcessed >= $itemBudget) {
                        $status = JobRunStatus::ITEM_BUDGET_REACHED;
                        break;
                    }

                    if ($this->elapsedSeconds($startedAt) >= $timeBudgetSeconds) {
                        $status = JobRunStatus::TIME_BUDGET_REACHED;
                        break;
                    }

                    if (! $this->lock->isHeldBy($jobId, $lockToken, $this->clock->now())) {
                        return new JobRunResult(JobRunStatus::LOCK_LOST, $itemsProcessed);
                    }

                    $step = $job->processNext($checkpoint);

                    if ($step === null) {
                        break;
                    }

                    ++$itemsProcessed;
                    $checkpoint = $step->checkpoint();

                    if (! $this->lock->isHeldBy($jobId, $lockToken, $this->clock->now())) {
                        return new JobRunResult(JobRunStatus::LOCK_LOST, $itemsProcessed);
                    }

                    $state = $state->withCheckpoint($checkpoint, $itemsProcessed);
                    $this->stateStore->save($jobId, $state);

                    if ($step->isComplete()) {
                        break;
                    }
                }

                $finishedAt = $this->clock->now();

                if (! $this->lock->isHeldBy($jobId, $lockToken, $finishedAt)) {
                    return new JobRunResult(JobRunStatus::LOCK_LOST, $itemsProcessed);
                }

                $successfulState = $state->withRunSucceeded($finishedAt, $itemsProcessed);
                $this->stateStore->save($jobId, $successfulState);

                return new JobRunResult($status, $itemsProcessed);
            } catch (Throwable $failure) {
                return $this->recordFailure($jobId, $lockToken, $state, $itemsProcessed, $failure);
            }
        } finally {
            $this->lock->release($jobId, $lockToken);
        }
    }

    private function recordFailure(
        string $jobId,
        string $lockToken,
        JobState $state,
        int $itemsProcessed,
        Throwable $failure
    ): JobRunResult {
        $failedAt = $this->clock->now();

        if (! $this->lock->isHeldBy($jobId, $lockToken, $failedAt)) {
            return new JobRunResult(JobRunStatus::LOCK_LOST, $itemsProcessed, $failure->getMessage());
        }

        $state = $state->withRunFailed($failedAt, $itemsProcessed, $failure->getMessage());
        $this->stateStore->save($jobId, $state);

        return new JobRunResult(JobRunStatus::FAILED, $itemsProcessed, $failure->getMessage());
    }

    private function elapsedSeconds(DateTimeImmutable $startedAt): int
    {
        return max(0, $this->clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }
}
