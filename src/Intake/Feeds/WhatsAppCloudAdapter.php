<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use RuntimeException;

/**
 * ADR 0033: a placeholder for a WhatsApp Business Cloud API number. Registered so a WhatsApp source fails
 * with a clear reason, but disabled: the polling job never selects these sources. Forwarded WhatsApp messages
 * already arrive as email. Building it needs a business number and a webhook (docs/phase-3-channels.md).
 */
final class WhatsAppCloudAdapter
{
    public const TYPE = SourceType::WHATSAPP_FORWARD;
    public const ENABLED = false;

    public function poll(Source $source): int
    {
        throw new RuntimeException('WhatsApp sources are not configured: there is no WhatsApp Business Cloud API number or webhook yet. See the WhatsApp checklist in docs/phase-3-channels.md. Until then, forwarded WhatsApp messages are read from the intake mailbox like any email.');
    }
}
