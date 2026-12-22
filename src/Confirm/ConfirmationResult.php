<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use InvalidArgumentException;

final readonly class ConfirmationResult
{
    public function __construct(
        public ConfirmationOutcome $outcome,
        public ?ConfirmationReason $reason = null,
        public ?int $queueId = null
    ) {
        if (($queueId !== null && $queueId < 1) || ($outcome === ConfirmationOutcome::SUPPRESSED && $reason === null)) {
            throw new InvalidArgumentException('A confirmation result needs a positive queue ID and a reason when suppressed.');
        }
    }

    public static function fromQueue(MailQueueRecord $record): self
    {
        return new self(ConfirmationOutcome::fromQueueStatus($record->status), match ($record->status) {
            MailQueueStatus::SUPPRESSED => ConfirmationReason::TEST_MODE,
            MailQueueStatus::FAILED => ConfirmationReason::DELIVERY_FAILED,
            default => null,
        }, $record->id);
    }
}
