<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

use RuntimeException;

/** The one wp_remote_post() wrapper (AI and OCR providers): no redirects, a 64 KiB response cap. Tests extend it. */
class HttpClient
{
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
            throw new RuntimeException('HTTP request failed or timed out.');
        }

        return new HttpResponse((int) wp_remote_retrieve_response_code($response), (string) wp_remote_retrieve_body($response));
    }
}
