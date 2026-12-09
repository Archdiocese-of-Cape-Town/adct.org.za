<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

use ADCT\ParishIntake\Core\Ports\AiCallGateInterface;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStoreInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Counts and paces OCR.space calls on its own option and daily bucket, independent of the AI gate.
 * A unit is spent before the call, since a reply that never arrives still used the free tier.
 */
final class OcrCallGate implements AiCallGateInterface
{
    private const COOLDOWN_OPTION = 'adct_parish_intake_ocr_backoff_until';
    private const DAILY_BUCKET = 'adct_pi_ocr_daily_calls';

    public function __construct(
        private readonly ActionTokenRateLimitStoreInterface $limits,
        private readonly ClockInterface $clock,
        private readonly int $dailyCap = 25,
    ) {
        if ($dailyCap < 1 || $dailyCap > 1000) {
            throw new InvalidArgumentException('OCR daily cap must be between 1 and 1000.');
        }
    }

    /** A rate limit cools the whole site down, so the next run does not walk into the same wall. */
    public function reserve(): bool
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        return (int) get_option(self::COOLDOWN_OPTION, 0) <= $now->getTimestamp()
            && $this->limits->consume(hash('sha256', self::DAILY_BUCKET), $now->setTime(0, 0), $this->dailyCap);
    }

    public function backOff(int $seconds): void
    {
        $until = $this->clock->now()->getTimestamp() + max(0, $seconds);
        update_option(self::COOLDOWN_OPTION, max((int) get_option(self::COOLDOWN_OPTION, 0), $until), false);
    }
}
