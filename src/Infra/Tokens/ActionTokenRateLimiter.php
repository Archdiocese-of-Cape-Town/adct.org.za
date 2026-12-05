<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Hourly per-email and per-IP limits on link requests; buckets are keyed by HMAC, never the raw value. */
final class ActionTokenRateLimiter
{
    public const EMAIL_REQUEST_LIMIT = 3;
    public const IP_REQUEST_LIMIT = 20;
    public const WINDOW_SECONDS = 3600;

    /** @param string|null $hmacKey null reads wp_salt('auth') on first use */
    public function __construct(
        private ActionTokenRateLimitStoreInterface $store,
        private ClockInterface $clock,
        private ?string $hmacKey = null
    ) {
        if ($hmacKey !== null) {
            self::assertKeyLength($hmacKey);
        }
    }

    public function allowRequest(string $email, string $remoteAddress): bool
    {
        $hmacKey = $this->hmacKey ??= self::assertKeyLength(self::wordPressKey());
        $normalizedEmail = ActionTokenBinding::normalizeEmailAddress($email);
        $timestamp = intdiv($this->clock->now()->getTimestamp(), self::WINDOW_SECONDS) * self::WINDOW_SECONDS;
        $windowStart = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));

        $emailAllowed = $this->store->consume(
            hash_hmac('sha256', 'email:' . $normalizedEmail, $hmacKey),
            $windowStart,
            self::EMAIL_REQUEST_LIMIT
        );
        $ipAllowed = $this->store->consume(
            hash_hmac('sha256', 'ip:' . self::normalizeIpAddress($remoteAddress), $hmacKey),
            $windowStart,
            self::IP_REQUEST_LIMIT
        );

        return $emailAllowed && $ipAllowed;
    }

    private static function wordPressKey(): string
    {
        if (! function_exists('wp_salt')) {
            throw new RuntimeException('WordPress authentication salts are not available.');
        }

        return \wp_salt('auth');
    }

    private static function assertKeyLength(string $hmacKey): string
    {
        if (strlen($hmacKey) < 32) {
            throw new InvalidArgumentException('The action token rate-limit key is too short.');
        }

        return $hmacKey;
    }

    private static function normalizeIpAddress(string $remoteAddress): string
    {
        $validated = filter_var(trim($remoteAddress), FILTER_VALIDATE_IP);
        $packed = is_string($validated) ? inet_pton($validated) : false;

        return is_string($packed) ? bin2hex($packed) : 'unknown';
    }
}
