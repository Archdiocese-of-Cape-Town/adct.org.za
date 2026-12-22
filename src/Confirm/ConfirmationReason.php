<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

/** Why a confirmation was not sent; the value is stored as the message's confirmation_reason. */
enum ConfirmationReason: string
{
    case BLOCKED_SENDER = 'blocked_sender';
    case AUTOMATED_OR_LIST = 'automated_or_list';
    case NO_SAFE_RECIPIENT = 'no_safe_recipient';
    case NO_CANDIDATES = 'no_candidates';
    case DUPLICATE = 'duplicate';
    case TEST_MODE = 'test_mode_suppressed';
    case DELIVERY_FAILED = 'delivery_failed';
    case QUEUE_CONFLICT = 'queue_conflict';
    case RAW_MESSAGE_UNAVAILABLE = 'raw_message_unavailable';
}
