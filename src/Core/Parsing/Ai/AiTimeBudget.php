<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Parsing\Ai;

use Closure;
use InvalidArgumentException;

/**
 * Wall-clock budget for AI calls in one PHP request (a job run), kept below the 180 s job lock.
 *
 * A request is only started when both the message and the run can still afford its full timeout,
 * so neither budget is ever exceeded.
 */
final class AiTimeBudget
{
    public const REQUEST_TIMEOUT_SECONDS = 20;
    public const PER_MESSAGE_SECONDS = 60;
    public const PER_RUN_SECONDS = 120;

    /** @var Closure(): float */
    private Closure $seconds;

    private float $runSpent = 0.0;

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
    }

    public function now(): float
    {
        return ($this->seconds)();
    }

    public function allowsRequest(float $messageSpent): bool
    {
        return $messageSpent + self::REQUEST_TIMEOUT_SECONDS <= $this->perMessageSeconds
            && $this->runSpent + self::REQUEST_TIMEOUT_SECONDS <= $this->perRunSeconds;
    }

    public function record(float $seconds): void
    {
        $this->runSpent += max(0.0, $seconds);
    }
}
