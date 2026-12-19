<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;


/** A handler that consumes the token inside its own transaction, and can recover a used token's outcome. */
interface AtomicActionTokenHandlerInterface extends ActionTokenActionHandlerInterface
{
    public function performAtomic(
        ActionTokenBinding $binding,
        string $token,
        ActionTokenService $tokens,
        string $reason
    ): ActionTokenOutcome;

    public function recover(ActionTokenBinding $binding): ActionTokenOutcome;
}
