<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Directory\SenderLookupResult;

/**
 * ADR 0023 / open owner decision #200: may a verified contact's change to a published event go live
 * without review? Answered from the row and a live sender lookup, never from the approved_via label.
 */
interface PublicationAuthorityInterface
{
    /** @param array<string, mixed> $row the locked candidate row */
    public function allowsContactChange(array $row, SenderLookupResult $sender): bool;
}
