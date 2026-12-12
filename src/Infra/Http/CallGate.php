<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Daily cap and cooldown for one paid provider ('ai' or 'ocr'), each in its own option and UTC-day bucket.
 * A unit is spent before the call, since a reply that never arrives still used the quota. Tests extend it.
 */
class CallGate
{
    public const AI = 'ai';
    public const OCR = 'ocr';

    public function __construct(
        private readonly ActionTokenRateLimitStore $limits,
        private readonly ClockInterface $clock,
        private readonly string $provider,
        private readonly int $dailyCap,
    ) {
        if ($dailyCap < 1 || $dailyCap > 1000) {
            throw new InvalidArgumentException(strtoupper($provider) . ' daily cap must be between 1 and 1000.');
        }
    }

    /** A cooling-down gate spends no unit. */
    public function reserve(): bool
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        return (int) get_option($this->cooldownOption(), 0) <= $now->getTimestamp()
            && $this->limits->consume(hash('sha256', 'adct_pi_' . $this->provider . '_daily_calls'), $now->setTime(0, 0), $this->dailyCap);
    }

    /** A rate limit cools the whole site down, so the next run does not walk into the same wall; never shortens one. */
    public function backOff(int $seconds): void
    {
        $until = $this->clock->now()->getTimestamp() + max(0, $seconds);
        update_option($this->cooldownOption(), max((int) get_option($this->cooldownOption(), 0), $until), false);
    }

    private function cooldownOption(): string
    {
        return 'adct_parish_intake_' . $this->provider . '_backoff_until';
    }
}
