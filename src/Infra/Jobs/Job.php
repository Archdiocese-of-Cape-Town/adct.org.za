<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use DateTimeImmutable;
use InvalidArgumentException;

/** A resumable unit of background work: the runner calls processNext() until it returns null or completes. */
abstract class Job
{
    private string $jobId;
    private string $jobLabel;
    private int $dueIntervalSeconds;

    public function __construct(string $jobId, string $jobLabel, int $dueIntervalSeconds)
    {
        if (trim($jobLabel) === '') {
            throw new InvalidArgumentException('A job label is required.');
        }

        if ($dueIntervalSeconds < 1) {
            throw new InvalidArgumentException('A job due interval must be positive.');
        }

        $this->jobId = self::assertValidId($jobId);
        $this->jobLabel = $jobLabel;
        $this->dueIntervalSeconds = $dueIntervalSeconds;
    }

    /** Job IDs become option and cron-hook names, so they are restricted to a safe alphabet. */
    public static function assertValidId(string $jobId): string
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $jobId) !== 1) {
            throw new InvalidArgumentException('Job IDs must be lowercase letters, digits, and underscores.');
        }

        return $jobId;
    }

    final public function id(): string
    {
        return $this->jobId;
    }

    final public function label(): string
    {
        return $this->jobLabel;
    }

    public function isDue(DateTimeImmutable $now, JobState $state): bool
    {
        return $state->lastRunAt === null
            || $now->getTimestamp() >= $state->lastRunAt->getTimestamp() + $this->dueIntervalSeconds;
    }

    /** Called once per run after the lock is taken; override to reset per-run state. */
    public function beginRun(): void
    {
    }

    /** As beginRun(), for a run a person asked for; override when that should skip a wait cron must keep. */
    public function beginManualRun(): void
    {
        $this->beginRun();
    }

    /** Process one item from the checkpoint, or return null when no work remains. */
    abstract public function processNext(?string $checkpoint): ?JobStepResult;
}
