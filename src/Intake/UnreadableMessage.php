<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use RuntimeException;
use Throwable;

/** Wraps a failure to fetch or parse one message, so the poller counts it against that message. */
final class UnreadableMessage extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('The message could not be read.', 0, $previous);
    }

    public function cause(): Throwable
    {
        return $this->getPrevious() ?? $this;
    }
}
