<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Support;

/** Wall-clock seconds since construction. Not final: tests subclass it with fixed or growing times. */
class SystemStopwatch
{
    private readonly float $startedAt;

    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    public function elapsedSeconds(): float
    {
        return microtime(true) - $this->startedAt;
    }
}
