<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

final class HttpResponse
{
    /** @param array<string, string> $headers lower-case names (GET only) */
    public function __construct(public readonly int $status, public readonly string $body, public readonly array $headers = [])
    {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }
}
