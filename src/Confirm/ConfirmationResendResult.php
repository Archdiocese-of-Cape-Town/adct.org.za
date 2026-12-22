<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use DateTimeImmutable;

/** What one accepted resend did, for the reviewer's notice. */
final readonly class ConfirmationResendResult
{
    public function __construct(
        public ConfirmationOutcome $outcome,
        public string $recipient,
        public int $queueId,
        public DateTimeImmutable $sentAt,
        public DateTimeImmutable $nextAllowedAt
    ) {
    }
}
