<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

final class HttpResponse
{
    public function __construct(public readonly int $status, public readonly string $body)
    {
    }
}
