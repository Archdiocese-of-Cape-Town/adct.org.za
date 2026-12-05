<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;


/** Shows (preview) and carries out (perform) what one token purpose does. */
interface ActionTokenActionHandlerInterface
{
    public function purpose(): ActionTokenPurpose;

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview;

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome;
}
