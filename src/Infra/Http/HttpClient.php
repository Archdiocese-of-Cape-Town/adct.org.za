<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

use RuntimeException;

/**
 * The one outbound HTTP wrapper. POST (AI and OCR providers): no redirects, a 64 KiB response cap.
 * GET (calendar, PDF and web feed sources, ADR 0031): https only, every A/AAAA address of each hop public and
 * pinned for cURL, wp_safe_remote_get as well, redirects followed by hand so each hop is re-checked, a timeout
 * and a byte cap. Tests extend it.
 */
class HttpClient
{
    public const MAX_REDIRECTS = 3;
    /** The exception code post() uses when the request timed out (cURL's own number), for the usage report. */
    public const TIMED_OUT = 28;

    public function isAvailable(): bool
    {
        return function_exists('wp_remote_post');
    }

    /** @param array<string, string> $headers */
    public function post(string $url, array $headers, string $body, int $timeout): HttpResponse
    {
        if (! $this->isAvailable()) {
            throw new RuntimeException('The HTTP transport is unavailable.');
        }

        $response = wp_remote_post($url, [
            'headers' => $headers,
            'timeout' => $timeout,
            'body' => $body,
            'redirection' => 0,
            'limit_response_size' => 65536,
        ]);

        if (is_wp_error($response)) {
            $timedOut = self::isTimeout((string) $response->get_error_message());
            throw new RuntimeException($timedOut ? 'HTTP request timed out.' : 'HTTP request failed.', $timedOut ? self::TIMED_OUT : 0);
        }

        return new HttpResponse((int) wp_remote_retrieve_response_code($response), (string) wp_remote_retrieve_body($response));
    }

    /** Whether a transport error message describes a timeout (cURL error 28 or the socket transport's wording). */
    public static function isTimeout(string $message): bool
    {
        return preg_match('/timed out|cURL error 28\b/i', $message) === 1;
    }

    /**
     * @param array<string, string> $headers e.g. If-None-Match
     * @throws RuntimeException with a message safe to store as a source error
     */
    public function get(string $url, array $headers, int $timeout, int $maxBytes): HttpResponse
    {
        if (! function_exists('wp_safe_remote_get')) {
            throw new RuntimeException('The HTTP transport is unavailable.');
        }
        // One deadline for the whole chain, so redirects cannot multiply the timeout.
        $deadline = microtime(true) + $timeout;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
                throw new RuntimeException('Only https addresses are fetched.');
            }
            $left = (int) ceil($deadline - microtime(true));
            if ($left < 1) {
                throw new RuntimeException('The address could not be fetched (refused, unsafe or timed out).');
            }
            // Vetted last among pre_http_request filters, so a request another filter answers (a test double)
            // never reaches DNS; then cURL connects to the vetted address, so a rebinding answer cannot move it.
            $pin = null;
            $vet = function (mixed $preempt, array $args, string $target) use (&$pin): mixed {
                if ($preempt === false && ($pin = $this->pin($target)) === null) {
                    throw new RuntimeException('The address could not be fetched (refused, unsafe or timed out).');
                }

                return $preempt;
            };
            $resolve = static function ($handle) use (&$pin): void {
                if ($pin !== null) {
                    curl_setopt($handle, CURLOPT_RESOLVE, [$pin]);
                }
            };
            add_filter('pre_http_request', $vet, PHP_INT_MAX, 3);
            add_action('http_api_curl', $resolve, 10, 1);
            try {
                $response = wp_safe_remote_get($url, [
                    'headers' => $headers,
                    'timeout' => $left,
                    'redirection' => 0,
                    'reject_unsafe_urls' => true,
                    // One byte over the cap tells a full file from one that was cut off.
                    'limit_response_size' => $maxBytes + 1,
                ]);
            } finally {
                remove_filter('pre_http_request', $vet, PHP_INT_MAX);
                remove_action('http_api_curl', $resolve, 10);
            }
            if (is_wp_error($response)) {
                throw new RuntimeException('The address could not be fetched (refused, unsafe or timed out).');
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $location = (string) wp_remote_retrieve_header($response, 'location');
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== '') {
                $url = \WP_Http::make_absolute_url($location, $url);
                continue;
            }
            $body = (string) wp_remote_retrieve_body($response);
            if (strlen($body) > $maxBytes) {
                throw new RuntimeException('The file is larger than ' . $maxBytes . ' bytes.');
            }
            $kept = [];
            foreach (['etag', 'last-modified', 'content-type'] as $name) {
                $value = wp_remote_retrieve_header($response, $name);
                $kept[$name] = is_array($value) ? (string) end($value) : (string) $value;
            }

            return new HttpResponse($status, $body, $kept);
        }

        throw new RuntimeException('Too many redirects.');
    }

    /**
     * The CURLOPT_RESOLVE entry ("host:port:address") for $url, or null when its host does not resolve or any of
     * its A/AAAA addresses is not public. WordPress's own check misses link-local, CGNAT and IPv6 answers.
     */
    private function pin(string $url): ?string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $addresses = $host === '' ? [] : $this->addresses($host);
        if ($addresses === [] || array_filter($addresses, static fn (string $ip): bool => ! self::isPublicAddress($ip)) !== []) {
            return null;
        }
        usort($addresses, static fn (string $a, string $b): int => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return $host . ':' . (parse_url($url, PHP_URL_PORT) ?: 443) . ':' . (str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0]);
    }

    /** @return list<string> the host's A and AAAA addresses (the host itself when it is an address) */
    protected function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        return array_values(array_filter(array_map(
            static fn (array $record): string => (string) ($record['ip'] ?? $record['ipv6'] ?? ''),
            is_array($records) ? $records : []
        )));
    }

    /** Not private, loopback, link-local, reserved, CGNAT (100.64/10), benchmark (198.18/15), IPv4-mapped, NAT64 or 6to4. */
    public static function isPublicAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = (string) inet_pton($ip);
        foreach (['100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24', '::ffff:0:0/96', '64:ff9b::/96', '2002::/16', 'fec0::/10'] as $range) {
            [$network, $bits] = explode('/', $range);
            $base = (string) inet_pton($network);
            $bytes = intdiv((int) $bits, 8);
            $mask = $bits % 8 === 0 ? '' : chr((0xFF << (8 - $bits % 8)) & 0xFF);
            if (strlen($base) === strlen($packed) && substr($packed, 0, $bytes) === substr($base, 0, $bytes)
                && ($mask === '' || (ord($packed[$bytes]) & ord($mask)) === ord($base[$bytes]))) {
                return false;
            }
        }

        return true;
    }
}
