<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use InvalidArgumentException;

/**
 * ADR 0030: the site-wide switch for reminders to overdue parishes (off until an operator turns it on), the
 * cadence used where a parish has none of its own, and the shortest gap between two reminders to one parish.
 */
final readonly class ParishReminderSettings
{
    public const DEFAULT_CADENCE_DAYS = 30;
    public const DEFAULT_MINIMUM_GAP_DAYS = 14;
    public const MAX_DAYS = 365;
    public const ENABLED_OPTION = 'adct_pi_parish_reminders_enabled';
    public const CADENCE_OPTION = 'adct_pi_parish_default_cadence_days';
    public const GAP_OPTION = 'adct_pi_parish_reminder_gap_days';

    public function __construct(
        public bool $enabled = false,
        public int $defaultCadenceDays = self::DEFAULT_CADENCE_DAYS,
        public int $minimumGapDays = self::DEFAULT_MINIMUM_GAP_DAYS
    ) {
        if ($defaultCadenceDays < 1 || $defaultCadenceDays > self::MAX_DAYS) {
            throw new InvalidArgumentException('The default parish cadence must be 1 to ' . self::MAX_DAYS . ' days.');
        }
        if ($minimumGapDays < 1 || $minimumGapDays > self::MAX_DAYS) {
            throw new InvalidArgumentException('The gap between parish reminders must be 1 to ' . self::MAX_DAYS . ' days.');
        }
    }

    /** @throws InvalidArgumentException for a period that is not a whole number of days in range */
    public static function fromValues(bool $enabled, mixed $cadenceDays, mixed $minimumGapDays): self
    {
        $int = static fn (mixed $value): int => is_int($days = filter_var($value, FILTER_VALIDATE_INT)) ? $days : -1;

        return new self($enabled, $int($cadenceDays), $int($minimumGapDays));
    }

    /** Read on every cron tick and report view, so corrupt periods fall back to the defaults instead of throwing. */
    public static function fromOptions(): self
    {
        $enabled = get_option(self::ENABLED_OPTION, '0') === '1';
        try {
            return self::fromValues(
                $enabled,
                get_option(self::CADENCE_OPTION, self::DEFAULT_CADENCE_DAYS),
                get_option(self::GAP_OPTION, self::DEFAULT_MINIMUM_GAP_DAYS)
            );
        } catch (InvalidArgumentException) {
            return new self($enabled);
        }
    }
}
