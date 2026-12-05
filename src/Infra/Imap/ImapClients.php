<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Imap;

use ADCT\ParishIntake\Core\Ingestion\Imap\ImapMailbox;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\Imap\TransportInterface;
use ADCT\ParishIntake\Core\Ports\MailboxInterface;
use ADCT\ParishIntake\Core\Ports\MailboxMoveReceiptProviderInterface;
use ADCT\ParishIntake\Core\Ports\ProcessedMailRetentionInterface;
use InvalidArgumentException;

/**
 * Chooses the IMAP client. ImapEngine is the default; define('ADCT_PI_IMAP_CLIENT', 'legacy')
 * in wp-config.php selects the hand-written client until CI proves parity (removed in S8).
 */
final class ImapClients
{
    public const IMAPENGINE = 'imapengine';
    public const LEGACY = 'legacy';
    public const CONSTANT = 'ADCT_PI_IMAP_CLIENT';

    public static function configured(): string
    {
        return self::parse(defined(self::CONSTANT) ? constant(self::CONSTANT) : null);
    }

    /** Null (constant not defined) means the default. */
    public static function parse(mixed $value): string
    {
        if ($value === null) {
            return self::IMAPENGINE;
        }

        $client = is_string($value) ? strtolower(trim($value)) : $value;

        if ($client !== self::IMAPENGINE && $client !== self::LEGACY) {
            throw new InvalidArgumentException(self::CONSTANT . " must be 'imapengine' or 'legacy'.");
        }

        return $client;
    }

    public static function open(
        MailboxConnectionConfig $config,
        ?string $client = null,
        ?TransportInterface $transport = null,
    ): MailboxInterface&MailboxMoveReceiptProviderInterface&ProcessedMailRetentionInterface {
        return match ($client ?? self::configured()) {
            self::LEGACY => new ImapMailbox($config, $transport),
            self::IMAPENGINE => new ImapEngineMailbox($config, $transport),
            default => throw new InvalidArgumentException('Unknown IMAP client.'),
        };
    }
}
