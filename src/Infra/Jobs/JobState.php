<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use DateTimeImmutable;
use InvalidArgumentException;

final class JobState
{
    public function __construct(
        public readonly ?string $checkpoint = null,
        public readonly ?DateTimeImmutable $lastRunAt = null,
        public readonly ?DateTimeImmutable $lastSuccessAt = null,
        public readonly ?string $lastErrorMessage = null,
        public readonly ?DateTimeImmutable $lastErrorAt = null,
        public readonly int $itemsProcessed = 0,
        public readonly ?string $lastTrigger = null,
        public readonly int $consecutiveFailures = 0
    ) {
        if ($itemsProcessed < 0 || $consecutiveFailures < 0) {
            throw new InvalidArgumentException('The processed item count cannot be negative.');
        }

        if (($lastErrorMessage === null) !== ($lastErrorAt === null)) {
            throw new InvalidArgumentException('A job error must have both a message and a timestamp.');
        }
    }

    public static function empty(): self
    {
        return new self();
    }

    public function withRunStarted(DateTimeImmutable $startedAt, string $trigger = 'internal'): self
    {
        return $this->with(['lastRunAt' => $startedAt, 'itemsProcessed' => 0, 'lastTrigger' => $trigger]);
    }

    public function withCheckpoint(?string $checkpoint, int $itemsProcessed): self
    {
        return $this->with(['checkpoint' => $checkpoint, 'itemsProcessed' => $itemsProcessed]);
    }

    public function withRunSucceeded(DateTimeImmutable $succeededAt, int $itemsProcessed): self
    {
        return $this->with([
            'lastSuccessAt' => $succeededAt,
            'itemsProcessed' => $itemsProcessed,
            'consecutiveFailures' => 0,
        ]);
    }

    public function withRunFailed(DateTimeImmutable $failedAt, int $itemsProcessed, string $message): self
    {
        return $this->with([
            'lastErrorMessage' => $message,
            'lastErrorAt' => $failedAt,
            'itemsProcessed' => $itemsProcessed,
            'consecutiveFailures' => $this->consecutiveFailures + 1,
        ]);
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
