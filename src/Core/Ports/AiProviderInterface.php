<?php

namespace ADCT\ParishIntake\Core\Ports;

use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\ParseResult;

interface AiProviderInterface
{
    public function name(): string;

    public function isAvailable(): bool;

    public function enrich(Message $message, ParseResult $result): array;

    /** The model that answered, recorded on the candidate; null when the provider has none. */
    public function model(): ?string;
}
