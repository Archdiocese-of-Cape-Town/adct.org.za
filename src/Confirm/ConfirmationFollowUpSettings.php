<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use InvalidArgumentException;

/**
 * ADR 0029: one reminder after $reminderDays, expiry after $expiryDays, both counted from the last preview.
 * Expiry stays under the mail queue's 30-day pruning of sent rows, which the Confirm link still needs, and
 * within the reminder's link lifetime (14 days), so a draft never waits on links that no longer work.
 */
final readonly class ConfirmationFollowUpSettings
{
    public const DEFAULT_REMINDER_DAYS = 3;
    public const DEFAULT_EXPIRY_DAYS = 10;
    public const MAX_REMINDER_DAYS = 21;
    public const MIN_EXPIRY_DAYS = 2;
    public const MAX_EXPIRY_DAYS = 28;
    public const REMINDER_DAYS_OPTION = 'adct_pi_confirmation_reminder_days';
    public const EXPIRY_DAYS_OPTION = 'adct_pi_confirmation_expiry_days';

    public function __construct(
        public int $reminderDays = self::DEFAULT_REMINDER_DAYS,
        public int $expiryDays = self::DEFAULT_EXPIRY_DAYS
    ) {
        if ($reminderDays < 1 || $reminderDays > self::MAX_REMINDER_DAYS) {
            throw new InvalidArgumentException('The confirmation reminder must be sent after 1 to ' . self::MAX_REMINDER_DAYS . ' days.');
        }
        if ($expiryDays < self::MIN_EXPIRY_DAYS || $expiryDays > self::MAX_EXPIRY_DAYS) {
            throw new InvalidArgumentException('Confirmations must expire after ' . self::MIN_EXPIRY_DAYS . ' to ' . self::MAX_EXPIRY_DAYS . ' days.');
        }
        if ($expiryDays <= $reminderDays) {
            throw new InvalidArgumentException('Confirmations must expire later than the reminder is sent.');
        }
        // The reminder's Confirm link lives as long as a CONFIRM token, so the draft must not wait longer.
        $linkDays = intdiv(ActionTokenPurpose::CONFIRM->defaultLifetimeSeconds(), 86400);
        if ($expiryDays > $reminderDays + $linkDays) {
            throw new InvalidArgumentException('Confirmations must expire within ' . $linkDays . ' days of the reminder, while its links still work.');
        }
    }

    /** @throws InvalidArgumentException for a value that is not a whole number of days in range */
    public static function fromValues(mixed $reminderDays, mixed $expiryDays): self
    {
        $int = static fn (mixed $value): int => is_int($days = filter_var($value, FILTER_VALIDATE_INT)) ? $days : -1;

        return new self($int($reminderDays), $int($expiryDays));
    }

    /** Read on every cron tick, so a corrupt pair falls back to the defaults instead of throwing. */
    public static function fromOptions(): self
    {
        try {
            return self::fromValues(
                get_option(self::REMINDER_DAYS_OPTION, self::DEFAULT_REMINDER_DAYS),
                get_option(self::EXPIRY_DAYS_OPTION, self::DEFAULT_EXPIRY_DAYS)
            );
        } catch (InvalidArgumentException) {
            return new self();
        }
    }
}
