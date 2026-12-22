<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

/**
 * The opt-in switch and daily cap for server-side poster OCR. Off until an administrator turns it on, since
 * it sends posters to a third party; the cap is a budget separate from AI's. Reads options only.
 */
final class OcrSettings
{
    public const ENABLED_OPTION = 'adct_pi_ocr_enabled';
    public const DAILY_CALL_LIMIT_OPTION = 'adct_pi_ocr_daily_call_limit';
    /** Enough for a bulletin week; small enough that a runaway loop cannot run up a bill. */
    public const DEFAULT_DAILY_CALL_LIMIT = 20;
    public const MIN_DAILY_CALL_LIMIT = 1;
    public const MAX_DAILY_CALL_LIMIT = 1000;

    private function __construct(
        private readonly bool $enabled,
        private readonly int $dailyCallLimit,
        private readonly ?string $configurationError
    ) {
    }

    public static function current(): self
    {
        return self::fromValues(
            get_option(self::ENABLED_OPTION, '0'),
            get_option(self::DAILY_CALL_LIMIT_OPTION, self::DEFAULT_DAILY_CALL_LIMIT)
        );
    }

    public static function fromValues(mixed $enabled, mixed $dailyCallLimit): self
    {
        $enabled = in_array($enabled, [true, 1, '1', 'true', 'on', 'yes'], true);
        $limit = filter_var($dailyCallLimit, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => self::MIN_DAILY_CALL_LIMIT, 'max_range' => self::MAX_DAILY_CALL_LIMIT],
        ]);
        $valid = is_int($limit);

        return new self(
            $enabled,
            $valid ? $limit : self::DEFAULT_DAILY_CALL_LIMIT,
            $enabled && ! $valid
                ? 'Poster OCR is enabled, but the daily call limit must be a whole number between '
                    . self::MIN_DAILY_CALL_LIMIT . ' and ' . self::MAX_DAILY_CALL_LIMIT . '.'
                : null
        );
    }

    /** False when the operator has not opted in: callers do nothing at all, it is not an error. */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function dailyCallLimit(): int
    {
        return $this->dailyCallLimit;
    }

    public function configurationError(): ?string
    {
        return $this->configurationError;
    }
}
