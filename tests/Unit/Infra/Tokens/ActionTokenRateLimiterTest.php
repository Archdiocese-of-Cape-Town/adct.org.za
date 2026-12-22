<?php

declare(strict_types=1);

namespace {
    if (! function_exists('wp_salt')) {
        function wp_salt(string $scheme = 'auth'): string
        {
            $GLOBALS['adct_test_wp_salt_calls'][] = $scheme;

            return 'test-rate-limit-hmac-key-with-at-least-32-bytes';
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Tokens {

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActionTokenRateLimiterTest extends TestCase
{
    private const SECRET = 'test-rate-limit-hmac-key-with-at-least-32-bytes';

    public function testEmailLimitIsSharedAcrossRequestIpAddresses(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $limiter = new ActionTokenRateLimiter($store, new RateLimitTestClock(), self::SECRET);

        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.1'));
        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.2'));
        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.3'));
        self::assertFalse($limiter->allowRequest('events@example.test', '203.0.113.4'));
    }

    public function testIpLimitIsSharedAcrossRequestedEmailAddresses(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $limiter = new ActionTokenRateLimiter($store, new RateLimitTestClock(), self::SECRET);

        for ($index = 0; $index < ActionTokenRateLimiter::IP_REQUEST_LIMIT; ++$index) {
            self::assertTrue($limiter->allowRequest(
                'contact' . $index . '@example.test',
                '203.0.113.5'
            ));
        }

        self::assertFalse($limiter->allowRequest('last@example.test', '203.0.113.5'));
    }

    /** ADR 0028: My events allows a small hourly number of submissions per user, each user separately. */
    public function testPortalSubmissionsAreCappedPerUserPerHour(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $clock = new RateLimitTestClock();
        $limiter = new ActionTokenRateLimiter($store, $clock, self::SECRET);

        for ($index = 0; $index < ActionTokenRateLimiter::PORTAL_SUBMISSION_LIMIT; ++$index) {
            self::assertTrue($limiter->allowPortalSubmission(7));
        }
        self::assertFalse($limiter->allowPortalSubmission(7));
        self::assertTrue($limiter->allowPortalSubmission(8), 'Another contact has their own allowance.');
        self::assertFalse($limiter->allowPortalSubmission(0), 'No user, no submission.');

        $clock->advance('+1 hour');
        self::assertTrue($limiter->allowPortalSubmission(7));
    }

    public function testRateLimitKeysAreHashedAndBucketsResetAfterOneHour(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $clock = new RateLimitTestClock();
        $limiter = new ActionTokenRateLimiter($store, $clock, self::SECRET);

        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.5'));

        foreach (array_keys($store->buckets) as $key) {
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $key);
            self::assertStringNotContainsString('events@example.test', $key);
            self::assertStringNotContainsString('203.0.113.5', $key);
        }

        $clock->advance('+1 hour');

        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.5'));
        self::assertCount(2, $store->buckets);
        self::assertSame(1, $store->buckets[array_key_first($store->buckets)]['count']);
    }

    public function testWithoutAKeyTheWordPressAuthSaltIsReadOnFirstUseOnly(): void
    {
        $GLOBALS['adct_test_wp_salt_calls'] = [];
        $limiter = new ActionTokenRateLimiter(new InMemoryActionTokenRateLimitStore(), new RateLimitTestClock());

        self::assertSame([], $GLOBALS['adct_test_wp_salt_calls']);
        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.5'));
        self::assertTrue($limiter->allowRequest('events@example.test', '203.0.113.5'));
        self::assertSame(['auth'], $GLOBALS['adct_test_wp_salt_calls']);
        unset($GLOBALS['adct_test_wp_salt_calls']);
    }

    public function testInvalidEmailAndRateLimitConfigurationAreRejected(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $limiter = new ActionTokenRateLimiter($store, new RateLimitTestClock(), self::SECRET);

        try {
            $limiter->allowRequest('not-an-email', '203.0.113.5');
            self::fail('The rate limiter must reject invalid email addresses.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $store->buckets);
        }

        $this->expectException(InvalidArgumentException::class);
        new ActionTokenRateLimiter($store, new RateLimitTestClock(), 'too-short');
    }

    public function testSignInLinksAreLimitedToOneAMinutePerAddressNotThreeAnHour(): void
    {
        $clock = new RateLimitTestClock();
        $limiter = new ActionTokenRateLimiter(new InMemoryActionTokenRateLimitStore(), $clock, self::SECRET);

        self::assertSame(0, $limiter->loginWait('dean@example.test', '203.0.113.1'));
        self::assertSame(60, $limiter->loginWait('DEAN@example.test', '203.0.113.2'));
        self::assertSame(0, $limiter->loginWait('other@example.test', '203.0.113.1'));

        for ($minute = 1; $minute <= ActionTokenRateLimiter::EMAIL_REQUEST_LIMIT + 1; ++$minute) {
            $clock->advance('+1 minute');
            self::assertSame(0, $limiter->loginWait('dean@example.test', '203.0.113.' . (10 + $minute)), 'minute ' . $minute);
        }
    }

    public function testSignInLinksKeepTheHourlyLimitPerDevice(): void
    {
        $store = new InMemoryActionTokenRateLimitStore();
        $limiter = new ActionTokenRateLimiter($store, new RateLimitTestClock(), self::SECRET);

        for ($index = 0; $index < ActionTokenRateLimiter::IP_REQUEST_LIMIT; ++$index) {
            self::assertSame(0, $limiter->loginWait('dean' . $index . '@example.test', '203.0.113.5'));
        }

        self::assertSame(ActionTokenRateLimiter::WINDOW_SECONDS, $limiter->loginWait('late@example.test', '203.0.113.5'));
        self::assertSame(0, $limiter->loginWait('late2@example.test', '203.0.113.6'));
        self::assertTrue($limiter->allowRequest('contact@example.test', '203.0.113.7'), 'The confirmation limits are untouched.');
    }

    /** Review finding: one IPv6 /64 holds 2^64 addresses, so the device bucket is the /64, not the address. */
    public function testAnIpv6ClientIsOneDevicePerSlash64(): void
    {
        $limiter = new ActionTokenRateLimiter(new InMemoryActionTokenRateLimitStore(), new RateLimitTestClock(), self::SECRET);

        for ($index = 0; $index < ActionTokenRateLimiter::IP_REQUEST_LIMIT; ++$index) {
            self::assertSame(0, $limiter->loginWait('dean' . $index . '@example.test', '2001:db8:1:2:' . dechex($index + 1) . '::' . dechex($index + 7)));
        }
        self::assertSame(
            ActionTokenRateLimiter::WINDOW_SECONDS,
            $limiter->loginWait('late@example.test', '2001:db8:1:2:ffff:ffff:ffff:ffff'),
            'Rotating the low 64 bits buys no new bucket.'
        );
        self::assertSame(0, $limiter->loginWait('late@example.test', '2001:db8:1:3::1'), 'The next /64 is another device.');
        self::assertSame(0, $limiter->loginWait('mapped@example.test', '::ffff:203.0.113.9'), 'An IPv4-mapped client is the IPv4 client, not the shared ::ffff:0:0/64.');
        self::assertSame(ActionTokenRateLimiter::LOGIN_COOLDOWN_SECONDS, $limiter->loginWait('mapped@example.test', '203.0.113.9'));
    }

    /** Review finding: sign-in links may not use the hourly mail cap that confirmations and approval notices share. */
    public function testSignInLinksHaveASiteWideHourlyCeilingBelowTheDefaultMailCap(): void
    {
        self::assertLessThan(\ADCT\ParishIntake\Infra\Mail\MailQueue::DEFAULT_HOURLY_CAP, ActionTokenRateLimiter::LOGIN_HOURLY_LIMIT);
        $clock = new RateLimitTestClock();
        $limiter = new ActionTokenRateLimiter(new InMemoryActionTokenRateLimitStore(), $clock, self::SECRET);

        // A rotating attacker: every request from a fresh /64 for a different published address.
        for ($index = 0; $index < ActionTokenRateLimiter::LOGIN_HOURLY_LIMIT; ++$index) {
            self::assertSame(0, $limiter->loginWait('office' . $index . '@example.test', '2001:db8:' . dechex($index) . '::1'), 'link ' . $index);
        }
        self::assertSame(
            ActionTokenRateLimiter::LOGIN_BUSY_WAIT_SECONDS,
            $limiter->loginWait('dean@example.test', '2001:db8:ffff::1')
        );

        $clock->advance('+1 hour');
        self::assertSame(0, $limiter->loginWait('dean@example.test', '2001:db8:ffff::1'), 'The ceiling is hourly.');
    }

    /** An IP over its limit asking for a dean's address does not use up the dean's minute. */
    public function testARefusedDeviceDoesNotSpendTheAddressCooldown(): void
    {
        $limiter = new ActionTokenRateLimiter(new InMemoryActionTokenRateLimitStore(), new RateLimitTestClock(), self::SECRET);
        for ($index = 0; $index < ActionTokenRateLimiter::IP_REQUEST_LIMIT; ++$index) {
            $limiter->loginWait('junk' . $index . '@example.test', '198.51.100.66');
        }

        self::assertSame(ActionTokenRateLimiter::WINDOW_SECONDS, $limiter->loginWait('dean@example.test', '198.51.100.66'));
        self::assertSame(0, $limiter->loginWait('dean@example.test', '203.0.113.1'));
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function clientAddresses(): iterable
    {
        $chain = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 10.0.0.9'];
        yield 'no trusted proxies: the header is ignored' => [$chain, '', '10.0.0.5'];
        yield 'an untrusted peer cannot forge the header' => [['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'], '10.0.0.5', '203.0.113.9'];
        yield 'a trusted proxy: the nearest untrusted hop' => [['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7'], '10.0.0.5', '198.51.100.7'];
        yield 'trusted hops are skipped by CIDR' => [$chain, ' 10.0.0.0/24 ', '198.51.100.7'];
        yield 'a CIDR that does not cover the peer' => [$chain, '10.0.1.0/24', '10.0.0.5'];
        yield 'an odd prefix length' => [['REMOTE_ADDR' => '10.0.0.130', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'], '10.0.0.128/25', '198.51.100.7'];
        yield 'a garbage hop stops the walk' => [['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, junk'], '10.0.0.5', '10.0.0.5'];
        yield 'every hop trusted: the furthest one' => [['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '10.0.0.8'], '10.0.0.0/8', '10.0.0.8'];
        yield 'no header from a trusted proxy' => [['REMOTE_ADDR' => '10.0.0.5'], '10.0.0.5', '10.0.0.5'];
        yield 'IPv6 proxy range' => [['REMOTE_ADDR' => '2001:db8::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8:ffff::2'], '2001:db8::/48', '2001:db8:ffff::2'];
        yield 'an IPv4 range never matches IPv6' => [['REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'], '0.0.0.0/0', '::1'];
        yield 'a malformed range is ignored' => [$chain, '10.0.0.5/99, nonsense', '10.0.0.5'];
    }

    /** @param array<string, string> $server */
    #[DataProvider('clientAddresses')]
    public function testTheClientAddressTrustsForwardedForOnlyFromAConfiguredProxy(array $server, string $trusted, string $expected): void
    {
        self::assertSame($expected, ActionTokenRateLimiter::clientAddress($server, $trusted));
    }

    public function testWithoutTheConstantNoProxyIsTrusted(): void
    {
        self::assertFalse(defined('ADCT_PI_TRUSTED_PROXIES'));
        self::assertSame('10.0.0.5', ActionTokenRateLimiter::clientAddress(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']));
    }
}

final class InMemoryActionTokenRateLimitStore extends ActionTokenRateLimitStore
{
    public function __construct()
    {
    }

    /**
     * @var array<string, array{window: string, count: int}>
     */
    public array $buckets = [];

    public function consume(
        string $scopeHash,
        DateTimeImmutable $windowStart,
        int $limit
    ): bool {
        $window = $windowStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $bucket = $this->buckets[$scopeHash] ?? ['window' => $window, 'count' => 0];

        if ($bucket['window'] !== $window) {
            $bucket = ['window' => $window, 'count' => 0];
        }

        if ($bucket['count'] >= $limit) {
            $this->buckets[$scopeHash] = $bucket;

            return false;
        }

        ++$bucket['count'];
        $this->buckets[$scopeHash] = $bucket;

        return true;
    }
}

final class RateLimitTestClock implements ClockInterface
{
    private DateTimeImmutable $instant;

    public function __construct()
    {
        $this->instant = new DateTimeImmutable(
            '2026-09-25 02:00:00',
            new DateTimeZone('Africa/Johannesburg')
        );
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }

    public function advance(string $interval): void
    {
        $this->instant = $this->instant->modify($interval);
    }
}
}
