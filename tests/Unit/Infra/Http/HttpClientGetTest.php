<?php

declare(strict_types=1);

namespace {
    if (! function_exists('wp_safe_remote_get')) {
        /** @param array<string, mixed> $args */
        function wp_safe_remote_get(string $url, array $args): mixed
        {
            $GLOBALS['adct_http_get_calls'][] = [$url, $args];

            return array_shift($GLOBALS['adct_http_get_replies']);
        }
    }
    if (! function_exists('wp_remote_retrieve_response_code')) {
        function wp_remote_retrieve_response_code(mixed $response): int|string
        {
            return is_array($response) ? (int) ($response['response']['code'] ?? 0) : '';
        }
    }
    if (! function_exists('wp_remote_retrieve_header')) {
        function wp_remote_retrieve_header(mixed $response, string $header): array|string
        {
            return is_array($response) ? ($response['headers'][strtolower($header)] ?? '') : '';
        }
    }
    if (! function_exists('wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body(mixed $response): string
        {
            return is_array($response) ? (string) ($response['body'] ?? '') : '';
        }
    }
    if (! function_exists('is_wp_error')) {
        function is_wp_error(mixed $thing): bool
        {
            return false;
        }
    }
    if (! class_exists('WP_Http')) {
        final class WP_Http
        {
            public static function make_absolute_url(string $relative, string $base): string
            {
                return str_contains($relative, '://') ? $relative : rtrim($base, '/') . '/' . ltrim($relative, '/');
            }
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Http {
    use ADCT\ParishIntake\Infra\Http\HttpClient;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    /** ADR 0031: GET for feeds is https only, safe-host checked by WordPress, capped, and re-checks every redirect. */
    final class HttpClientGetTest extends TestCase
    {
        protected function setUp(): void
        {
            $GLOBALS['adct_http_get_calls'] = [];
            $GLOBALS['adct_http_get_replies'] = [];
        }

        /** ADR 0032: the usage report tells a timeout from any other transport failure. */
        public function testATimeoutIsToldApartFromOtherTransportErrors(): void
        {
            self::assertTrue(HttpClient::isTimeout('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received'));
            self::assertTrue(HttpClient::isTimeout('fsocket timed out'));
            self::assertFalse(HttpClient::isTimeout('cURL error 6: Could not resolve host: api.example.test'));
            self::assertFalse(HttpClient::isTimeout('cURL error 280: something else'));
        }

        public function testAFetchIsSafeBoundedAndKeepsTheValidators(): void
        {
            $GLOBALS['adct_http_get_replies'][] = self::reply(200, 'BEGIN:VCALENDAR', ['etag' => '"v1"', 'last-modified' => 'Sun, 13 Dec 2026 08:00:00 GMT']);

            $response = (new HttpClient())->get('https://calendar.example.test/basic.ics', ['If-None-Match' => '"v0"'], 15, 100);

            self::assertSame(200, $response->status);
            self::assertSame('BEGIN:VCALENDAR', $response->body);
            self::assertSame('"v1"', $response->header('ETag'));
            [$url, $args] = $GLOBALS['adct_http_get_calls'][0];
            self::assertSame('https://calendar.example.test/basic.ics', $url);
            self::assertSame(0, $args['redirection']);
            self::assertTrue($args['reject_unsafe_urls']);
            self::assertSame(101, $args['limit_response_size']);
            self::assertLessThanOrEqual(15, $args['timeout']);
            self::assertSame(['If-None-Match' => '"v0"'], $args['headers']);
        }

        public function testPlainHttpIsRefusedBeforeAnyRequestAndARedirectToItIsRefusedToo(): void
        {
            $this->assertRefused('http://calendar.example.test/basic.ics', 'Only https');
            self::assertSame([], $GLOBALS['adct_http_get_calls']);

            $GLOBALS['adct_http_get_replies'][] = self::reply(302, '', ['location' => 'http://calendar.example.test/plain.ics']);
            $this->assertRefused('https://calendar.example.test/basic.ics', 'Only https');
        }

        public function testRedirectsAreFollowedByHandUpToALimit(): void
        {
            $GLOBALS['adct_http_get_replies'] = [self::reply(301, '', ['location' => 'https://cdn.example.test/c.ics']), self::reply(200, 'ok')];
            self::assertSame('ok', (new HttpClient())->get('https://calendar.example.test/basic.ics', [], 15, 100)->body);
            self::assertSame('https://cdn.example.test/c.ics', $GLOBALS['adct_http_get_calls'][1][0]);

            $GLOBALS['adct_http_get_replies'] = array_fill(0, 5, self::reply(302, '', ['location' => 'https://loop.example.test/']));
            $this->assertRefused('https://calendar.example.test/basic.ics', 'Too many redirects');
        }

        public function testAFileOverTheCapIsRefused(): void
        {
            $GLOBALS['adct_http_get_replies'][] = self::reply(200, str_repeat('x', 101));
            $this->assertRefused('https://calendar.example.test/basic.ics', 'larger than 100 bytes');
        }

        private function assertRefused(string $url, string $message): void
        {
            try {
                (new HttpClient())->get($url, [], 15, 100);
                self::fail('The fetch was not refused.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }

        /** @param array<string, string> $headers */
        private static function reply(int $code, string $body, array $headers = []): array
        {
            return ['response' => ['code' => $code], 'body' => $body, 'headers' => $headers];
        }
    }
}
