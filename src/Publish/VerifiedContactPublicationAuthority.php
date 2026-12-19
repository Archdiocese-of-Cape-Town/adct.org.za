<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;

/** The permissive answer to #200 (not wired): a sender verified now, linked to the candidate's parish. */
final class VerifiedContactPublicationAuthority implements PublicationAuthorityInterface
{
    public function allowsContactChange(array $row, SenderLookupResult $sender): bool
    {
        $parish = $row['parish_id'] ?? null;
        $parishId = is_int($parish) ? $parish : (is_string($parish) && preg_match('/^[1-9]\d*$/D', $parish) === 1 ? (int) $parish : 0);

        return $sender->trust === SenderTrust::VERIFIED && $parishId > 0 && in_array($parishId, $sender->parishIds, true);
    }
}
