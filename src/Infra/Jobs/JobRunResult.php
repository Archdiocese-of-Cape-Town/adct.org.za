<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use InvalidArgumentException;

final class JobRunResult
{
    public function __construct(
        public readonly JobRunStatus $status,
        public readonly int $itemsProcessed,
        public readonly ?string $errorMessage = null
    ) {
        if ($itemsProcessed < 0) {
            throw new InvalidArgumentException('The processed item count cannot be negative.');
        }
    }

    public function succeeded(): bool
    {
        return in_array($this->status, [
            JobRunStatus::COMPLETED,
            JobRunStatus::TIME_BUDGET_REACHED,
            JobRunStatus::ITEM_BUDGET_REACHED,
        ], true);
    }
}
