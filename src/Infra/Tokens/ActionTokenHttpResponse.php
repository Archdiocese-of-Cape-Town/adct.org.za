<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use InvalidArgumentException;

final class ActionTokenHttpResponse
{
    /**
     * @param array<string, string> $additionalHeaders
     * @param array<string, string> $contentSecurityPolicy Sources a page needs beyond default-src 'none' (directive => sources).
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $body,
        private array $additionalHeaders = [],
        private array $contentSecurityPolicy = []
    ) {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new InvalidArgumentException('The action token response status is invalid.');
        }
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        // A page may add sources, never loosen these.
        $fixed = ['form-action' => "'self'", 'base-uri' => "'none'", 'frame-ancestors' => "'none'", 'object-src' => "'none'"];
        $policy = ['default-src' => "'none'"] + array_diff_key($this->contentSecurityPolicy, $fixed) + $fixed;

        return [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => implode('; ', array_map(
                static fn (string $directive, string $sources): string => $directive . ' ' . $sources,
                array_keys($policy),
                $policy
            )),
        ] + $this->additionalHeaders;
    }
}
