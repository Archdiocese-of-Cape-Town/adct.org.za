<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use InvalidArgumentException;

/** ADR 0008 point 9: the global reminder switch and idle period; the per-approver switch lives on the approver. */
final readonly class ApprovalReminderSettings
{
    public const DEFAULT_DAYS = 3;
    public const MAX_DAYS = 365;
    public const ENABLED_OPTION = 'adct_pi_approval_reminders_enabled';
    public const DAYS_OPTION = 'adct_pi_approval_reminders_days';

    public function __construct(public bool $enabled = true, public int $days = self::DEFAULT_DAYS)
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('The approval reminder period must be between 1 and ' . self::MAX_DAYS . ' days.');
        }
    }

    /** Read on every cron tick, so a corrupt period disables reminders instead of throwing. */
    public static function fromOptions(): self
    {
        $days = filter_var(
            get_option(self::DAYS_OPTION, self::DEFAULT_DAYS),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_DAYS]]
        );
        return is_int($days)
            ? new self(get_option(self::ENABLED_OPTION, '1') === '1', $days)
            : new self(false, self::DEFAULT_DAYS);
    }
}
