<?php

declare(strict_types=1);

namespace {
    if (! function_exists('wp_safe_remote_get')) {
        /** @param array<string, mixed> $args */
        function wp_safe_remote_get(string $url, array $args): mixed
        {
            // Like WP_Http: pre_http_request first (the plugin's vetting may throw), then the cURL hook.
            $preempt = isset($GLOBALS['adct_http_hooks']['pre_http_request'])
                ? ($GLOBALS['adct_http_hooks']['pre_http_request'])($GLOBALS['adct_http_preempt'] ?? false, $args, $url)
                : false;
            $GLOBALS['adct_http_get_calls'][] = [$url, $args];
            if ($preempt !== false) {
                return $preempt;
            }
            if (isset($GLOBALS['adct_http_hooks']['http_api_curl'])) {
                ($GLOBALS['adct_http_hooks']['http_api_curl'])(null);
            }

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

namespace ADCT\ParishIntake\Infra\Http {
    /** The http_api_curl hook as HttpClient sees it: the pin it adds is run on a stand-in handle when the GET is made. */
    if (! function_exists('ADCT\ParishIntake\Infra\Http\add_action')) {
        function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
        {
            $GLOBALS['adct_http_hooks'][$hook] = $callback;

            return true;
        }

        function remove_action(string $hook, callable $callback, int $priority = 10): bool
        {
            unset($GLOBALS['adct_http_hooks'][$hook]);

            return true;
        }

        function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
        {
            return add_action($hook, $callback, $priority, $acceptedArgs);
        }

        function remove_filter(string $hook, callable $callback, int $priority = 10): bool
        {
            return remove_action($hook, $callback, $priority);
        }

        function curl_setopt(mixed $handle, int $option, mixed $value): bool
        {
            $GLOBALS['adct_http_curl_options'][$option] = $value;

            return true;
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
            $GLOBALS['adct_http_preempt'] = false;
            $GLOBALS['adct_http_curl_options'] = [];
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

            $response = self::client()->get('https://calendar.example.test/basic.ics', ['If-None-Match' => '"v0"'], 15, 100);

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
            // cURL is pinned to the vetted address, and the hook is gone afterwards.
            self::assertSame(['calendar.example.test:443:93.184.216.34'], $GLOBALS['adct_http_curl_options'][CURLOPT_RESOLVE]);
            self::assertArrayNotHasKey('http_api_curl', $GLOBALS['adct_http_hooks'] ?? []);

            $GLOBALS['adct_http_get_replies'][] = self::reply(200, 'ok');
            self::client(['2606:2800:220:1:248:1893:25c8:1946'])->get('https://calendar.example.test:8443/c.ics', [], 15, 100);
            self::assertSame(['calendar.example.test:8443:[2606:2800:220:1:248:1893:25c8:1946]'], $GLOBALS['adct_http_curl_options'][CURLOPT_RESOLVE]);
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
            self::assertSame('ok', self::client()->get('https://calendar.example.test/basic.ics', [], 15, 100)->body);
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
                self::client()->get($url, [], 15, 100);
                self::fail('The fetch was not refused.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }

        /** Review finding: WordPress's own check misses link-local, CGNAT and IPv6 answers. */
        public function testOnlyPublicAddressesCount(): void
        {
            foreach (['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946', '100.63.255.255', '100.128.0.1'] as $public) {
                self::assertTrue(HttpClient::isPublicAddress($public), $public);
            }
            foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '100.127.255.254', '0.0.0.0',
                '198.18.0.1', '::1', '::', 'fe80::1', 'fd00::1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2002:a00:1::1', 'not-an-ip'] as $private) {
                self::assertFalse(HttpClient::isPublicAddress($private), $private);
            }
        }

        /** Every A and AAAA answer must be public, so a public A record cannot hide an internal AAAA one. */
        public function testAHostWithAnyInternalAddressOrNoneIsRefusedBeforeAnyRequest(): void
        {
            foreach ([['93.184.216.34', 'fd00::1'], ['169.254.169.254'], []] as $addresses) {
                try {
                    self::client($addresses)->get('https://calendar.example.test/basic.ics', [], 15, 100);
                    self::fail('An unsafe host was fetched.');
                } catch (RuntimeException $failure) {
                    self::assertStringContainsString('refused, unsafe or timed out', $failure->getMessage());
                }
            }
            self::assertSame([], $GLOBALS['adct_http_get_calls'], 'refused in pre_http_request, before any connection');
            $GLOBALS['adct_http_get_replies'][] = self::reply(302, '', ['location' => 'https://internal.example.test/']);
            try {
                self::client(['93.184.216.34'], ['internal.example.test' => ['10.0.0.5']])->get('https://calendar.example.test/basic.ics', [], 15, 100);
                self::fail('A redirect to an internal host was followed.');
            } catch (RuntimeException $failure) {
                self::assertCount(1, $GLOBALS['adct_http_get_calls'], 'the redirect target is checked before it is requested');
            }
            self::assertArrayNotHasKey('pre_http_request', $GLOBALS['adct_http_hooks'] ?? [], 'the vetting filter is removed after a refusal too');
        }

        /** A request another pre_http_request filter answers (the integration checks' fixtures) never reaches DNS. */
        public function testAnAnsweredRequestIsNotVetted(): void
        {
            $GLOBALS['adct_http_preempt'] = self::reply(200, 'served');

            self::assertSame('served', self::client([])->get('https://calendar.example.test/basic.ics', [], 15, 100)->body);
            self::assertSame([], $GLOBALS['adct_http_curl_options']);
        }

        /**
         * @param list<string> $addresses every host's addresses, unless $byHost names it
         * @param array<string, list<string>> $byHost
         */
        private static function client(array $addresses = ['93.184.216.34'], array $byHost = []): HttpClient
        {
            return new class ($addresses, $byHost) extends HttpClient {
                public function __construct(private readonly array $fixed, private readonly array $byHost)
                {
                }

                protected function addresses(string $host): array
                {
                    return $this->byHost[$host] ?? $this->fixed;
                }
            };
        }

        /** @param array<string, string> $headers */
        private static function reply(int $code, string $body, array $headers = []): array
        {
            return ['response' => ['code' => $code], 'body' => $body, 'headers' => $headers];
        }
    }
}
