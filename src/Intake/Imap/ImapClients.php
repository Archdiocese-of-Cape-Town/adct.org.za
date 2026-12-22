<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

/** Opens the IMAP adapter (ADR 0027). The legacy client and its ADCT_PI_IMAP_CLIENT switch were removed in S8. */
final class ImapClients
{
    public const CONSTANT = 'ADCT_PI_IMAP_CLIENT';

    public static function open(MailboxConnectionConfig $config, ?StreamTransport $transport = null): MailboxInterface
    {
        self::noteRemovedSwitch(defined(self::CONSTANT) ? constant(self::CONSTANT) : null);

        return new ImapEngineMailbox($config, $transport);
    }

    /** A leftover define(ADCT_PI_IMAP_CLIENT, 'legacy') is logged and ignored; returns whether it was. */
    public static function noteRemovedSwitch(mixed $value): bool
    {
        if (! is_string($value) || strtolower(trim($value)) !== 'legacy') {
            return false;
        }

        error_log('[ADCT Parish Intake] ADCT_PI_IMAP_CLIENT is set to \'legacy\', but the legacy IMAP client was removed; using ImapEngine. Remove the constant from wp-config.php.');

        return true;
    }
}
