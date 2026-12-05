<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

/**
 * What an emailed token may do. Each case needs a handler in Context::actionTokenHandlers()
 * (ActionTokenPurposeTest enforces it).
 */
enum ActionTokenPurpose: string
{
    case CONFIRM = 'confirm';
    case DENY = 'deny';
    case EDIT = 'edit';
    /** Magic-link sign-in to the approval queue (ADR 0007); LoginHandler re-checks the live user. */
    case LOGIN = 'login';
    case APPROVE_EVENT = 'approve_event';
    case REJECT_EVENT = 'reject_event';
    /** Undo one recorded change (#71); the holder must still be an approver when acting. */
    case REVERT_CHANGE = 'revert_change';
    /** Take a published event down (ADR 0008 point 4); separate from REVERT_CHANGE so one token never grants both. */
    case UNPUBLISH_EVENT = 'unpublish_event';
    /** Switch an approver between per-item mail and the digest (#169). */
    case CHANGE_NOTIFY_MODE = 'change_notify_mode';

    public function defaultLifetimeSeconds(): int
    {
        return match ($this) {
            self::LOGIN => 30 * 60,
            self::CHANGE_NOTIFY_MODE => 7 * 24 * 60 * 60,
            default => 14 * 24 * 60 * 60,
        };
    }
}
