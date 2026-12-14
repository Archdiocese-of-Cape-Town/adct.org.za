<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

use RuntimeException;

/**
 * The one outbound HTTP wrapper. POST (AI and OCR providers): no redirects, a 64 KiB response cap.
 * GET (calendar and PDF sources, ADR 0031): https only, wp_safe_remote_get (no private or loopback hosts),
 * redirects followed by hand so each hop is re-checked, a timeout and a byte cap. Tests extend it.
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
            $response = wp_safe_remote_get($url, [
                'headers' => $headers,
                'timeout' => $left,
                'redirection' => 0,
                'reject_unsafe_urls' => true,
                // One byte over the cap tells a full file from one that was cut off.
                'limit_response_size' => $maxBytes + 1,
            ]);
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
}
