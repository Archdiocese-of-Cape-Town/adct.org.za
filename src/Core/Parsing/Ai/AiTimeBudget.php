<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Parsing\Ai;

use Closure;
use InvalidArgumentException;

/**
 * Time budget for AI calls in one job run, kept below the 180 s job lock.
 *
 * A request is only started when the message and the run can still afford its full timeout, and
 * when it would end within PER_RUN_WALL_SECONDS of the run's start, whatever else the run spent
 * time on (PDF and OCR extraction, parsing, steps started late in the run).
 */
final class AiTimeBudget
{
    public const REQUEST_TIMEOUT_SECONDS = 20;
    public const PER_MESSAGE_SECONDS = 60;
    public const PER_RUN_SECONDS = 120;
    /** Run start to the end of the last AI request: the 180 s job lock less a 30 s margin. */
    public const PER_RUN_WALL_SECONDS = 150;

    /** @var Closure(): float */
    private Closure $seconds;

    private float $runSpent = 0.0;

    private float $runStartedAt;

    /**
     * @param (callable(): float)|null $seconds Monotonic seconds; defaults to hrtime().
     */
    public function __construct(
        ?callable $seconds = null,
        private readonly int $perMessageSeconds = self::PER_MESSAGE_SECONDS,
        private readonly int $perRunSeconds = self::PER_RUN_SECONDS
    ) {
        if ($perMessageSeconds < 1 || $perRunSeconds < 1) {
            throw new InvalidArgumentException('AI time budgets must be positive.');
        }

        $this->seconds = $seconds === null
            ? static fn (): float => hrtime(true) / 1e9
            : Closure::fromCallable($seconds);
        $this->runStartedAt = $this->now();
    }

    /** A job run starts (after its lock is taken): the run budgets start again from now. */
    public function startRun(): void
    {
        $this->runSpent = 0.0;
        $this->runStartedAt = $this->now();
    }

    public function now(): float
    {
        return ($this->seconds)();
    }

    public function allowsRequest(float $messageSpent): bool
    {
        return $messageSpent + self::REQUEST_TIMEOUT_SECONDS <= $this->perMessageSeconds
            && $this->runSpent + self::REQUEST_TIMEOUT_SECONDS <= $this->perRunSeconds
            && $this->now() - $this->runStartedAt + self::REQUEST_TIMEOUT_SECONDS <= self::PER_RUN_WALL_SECONDS;
    }

    public function record(float $seconds): void
    {
        $this->runSpent += max(0.0, $seconds);
    }
}
