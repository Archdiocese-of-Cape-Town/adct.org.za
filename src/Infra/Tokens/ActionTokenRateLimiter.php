<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Per-email and per-IP limits on link requests; buckets are keyed by HMAC, never the raw value. */
final class ActionTokenRateLimiter
{
    public const EMAIL_REQUEST_LIMIT = 3;
    public const IP_REQUEST_LIMIT = 20;
    public const WINDOW_SECONDS = 3600;
    public const LOGIN_COOLDOWN_SECONDS = 60;
    /**
     * All sign-in links together per hour, well under the mail queue's default cap of 100, so a flood of
     * link requests (the form has no nonce by design) can never use the whole hourly mail allowance that
     * confirmation previews and approval notices share. Real use is a handful an hour.
     */
    public const LOGIN_HOURLY_LIMIT = 40;
    /** What loginWait() returns when LOGIN_HOURLY_LIMIT is used up, so the page can say the site is busy. */
    public const LOGIN_BUSY_WAIT_SECONDS = 900;
    /** ADR 0028: portal submissions, edits and cancellations per signed-in user per hour. */
    public const PORTAL_SUBMISSION_LIMIT = 10;

    /** @param string|null $hmacKey null reads wp_salt('auth') on first use */
    public function __construct(
        private ActionTokenRateLimitStore $store,
        private ClockInterface $clock,
        private ?string $hmacKey = null
    ) {
        if ($hmacKey !== null) {
            self::assertKeyLength($hmacKey);
        }
    }

    public function allowRequest(string $email, string $remoteAddress): bool
    {
        $emailAllowed = $this->consume('email:' . ActionTokenBinding::normalizeEmailAddress($email), self::WINDOW_SECONDS, self::EMAIL_REQUEST_LIMIT);
        $ipAllowed = $this->consume('ip:' . self::normalizeIpAddress($remoteAddress), self::WINDOW_SECONDS, self::IP_REQUEST_LIMIT);

        return $emailAllowed && $ipAllowed;
    }

    /**
     * Sign-in links: the hourly per-IP limit (an IPv6 client counts by its /64), then one link per address per
     * clock minute, then the hourly ceiling on all sign-in links. A refused IP never touches the address's
     * slot, so nobody can lock a dean out. Returns seconds to wait, 0 if allowed; WINDOW_SECONDS when the
     * device is over its limit and LOGIN_BUSY_WAIT_SECONDS when the site-wide ceiling is.
     */
    public function loginWait(string $email, string $remoteAddress): int
    {
        $address = ActionTokenBinding::normalizeEmailAddress($email);
        if (! $this->consume('ip:' . self::normalizeIpAddress($remoteAddress), self::WINDOW_SECONDS, self::IP_REQUEST_LIMIT)) {
            return self::WINDOW_SECONDS;
        }

        if (! $this->consume('login-email:' . $address, self::LOGIN_COOLDOWN_SECONDS, 1)) {
            return self::LOGIN_COOLDOWN_SECONDS;
        }

        return $this->consume('login-all', self::WINDOW_SECONDS, self::LOGIN_HOURLY_LIMIT) ? 0 : self::LOGIN_BUSY_WAIT_SECONDS;
    }

    /** One portal submission by this user, within the hourly cap. */
    public function allowPortalSubmission(int $userId): bool
    {
        return $userId > 0 && $this->consume('portal-user:' . $userId, self::WINDOW_SECONDS, self::PORTAL_SUBMISSION_LIMIT);
    }

    /**
     * The client address: REMOTE_ADDR, unless that is a proxy listed in ADCT_PI_TRUSTED_PROXIES
     * (comma-separated IPs/CIDRs), when it is the nearest X-Forwarded-For hop that is not one.
     *
     * @param array<string, mixed> $server
     */
    public static function clientAddress(array $server, ?string $trustedProxies = null): string
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? trim($server['REMOTE_ADDR']) : '';
        $trusted = $trustedProxies ?? (defined('ADCT_PI_TRUSTED_PROXIES') ? (string) constant('ADCT_PI_TRUSTED_PROXIES') : '');
        $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? null;
        if (! is_string($forwarded) || ! self::inRanges($remote, $trusted)) {
            return $remote;
        }
        $client = $remote;
        foreach (array_reverse(array_map('trim', explode(',', $forwarded))) as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $client = $hop;
            if (! self::inRanges($hop, $trusted)) {
                break;
            }
        }

        return $client;
    }

    private static function inRanges(string $ip, string $ranges): bool
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        foreach ($packed === false ? [] : explode(',', $ranges) as $range) {
            [$network, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
            $net = filter_var($network, FILTER_VALIDATE_IP) === false ? false : inet_pton((string) $network);
            $max = strlen($packed) * 8;
            $bits = $bits === null ? $max : (ctype_digit($bits) ? (int) $bits : -1);
            if ($net === false || strlen($net) !== strlen($packed) || $bits < 0 || $bits > $max) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $mask = $bits % 8 === 0 ? 0 : (0xFF << (8 - $bits % 8)) & 0xFF;
            if (substr($packed, 0, $bytes) === substr($net, 0, $bytes)
                && ($mask === 0 || (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask))) {
                return true;
            }
        }

        return false;
    }

    private function consume(string $scope, int $windowSeconds, int $limit): bool
    {
        $hmacKey = $this->hmacKey ??= self::assertKeyLength(self::wordPressKey());
        $timestamp = intdiv($this->clock->now()->getTimestamp(), $windowSeconds) * $windowSeconds;

        return $this->store->consume(
            hash_hmac('sha256', $scope, $hmacKey),
            (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC')),
            $limit
        );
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
        if (! is_string($packed)) {
            return 'unknown';
        }
        if (strlen($packed) === 16) {
            // An IPv4-mapped address is the IPv4 client; any other IPv6 client owns its whole /64, so
            // rotating the low 64 bits does not buy a fresh bucket.
            $packed = str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
                ? substr($packed, 12)
                : substr($packed, 0, 8) . str_repeat("\0", 8);
        }

        return bin2hex($packed);
    }
}
