<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

use RuntimeException;

/** @internal Signals a tagged NO/BAD inside ImapEngineConnection; never leaves it. */
final class ImapCommandRefused extends RuntimeException
{
}
