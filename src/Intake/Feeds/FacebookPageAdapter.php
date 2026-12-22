<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use RuntimeException;

/**
 * ADR 0033: a placeholder for reading a parish's Facebook Page. It is registered so a Facebook source fails
 * with a clear reason, but it is disabled: the polling job never selects these sources. Building it needs a
 * Meta app and Page access (docs/phase-3-channels.md, "Facebook checklist").
 */
final class FacebookPageAdapter
{
    public const TYPE = SourceType::FACEBOOK_PAGE;
    public const ENABLED = false;

    public function poll(Source $source): int
    {
        throw new RuntimeException('Facebook Page sources are not configured: the archdiocese needs a Meta app with Page Public Content Access, or a Page access token from the parish. See the Facebook checklist in docs/phase-3-channels.md. Until then, ask the parish to email events to the intake mailbox.');
    }
}
