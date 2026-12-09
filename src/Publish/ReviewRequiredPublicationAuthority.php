<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Directory\SenderLookupResult;

/** The shipped answer to #200: every contact change waits for a dean or reviewer, whoever sent it. */
final class ReviewRequiredPublicationAuthority implements PublicationAuthorityInterface
{
    public function allowsContactChange(array $row, SenderLookupResult $sender): bool
    {
        return false;
    }
}
