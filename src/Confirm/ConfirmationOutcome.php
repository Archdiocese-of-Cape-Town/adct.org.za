<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;

/** What happened to a confirmation email; the value is stored as the message's confirmation_status. */
enum ConfirmationOutcome: string
{
    case QUEUED = 'queued';
    case SENT = 'sent';
    case SUPPRESSED = 'suppressed';
    case FAILED = 'failed';

    public static function fromQueueStatus(MailQueueStatus $status): self
    {
        return match ($status) {
            MailQueueStatus::QUEUED, MailQueueStatus::SENDING => self::QUEUED,
            MailQueueStatus::SENT => self::SENT,
            MailQueueStatus::SUPPRESSED => self::SUPPRESSED,
            MailQueueStatus::FAILED => self::FAILED,
        };
    }
}
