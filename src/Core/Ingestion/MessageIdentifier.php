<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ingestion;

final class MessageIdentifier
{
    public static function fromMessageId(?string $messageId, int $uidValidity, int $uid): string
    {
        $messageId = preg_replace('/\s+/', '', trim((string) $messageId)) ?? '';

        if ($messageId !== '') {
            if (strlen($messageId) <= 191) {
                return $messageId;
            }

            return 'sha256:' . hash('sha256', $messageId);
        }

        return 'imap:' . $uidValidity . ':' . $uid;
    }

    /** A distinct identifier for a message whose Message-ID is already used by different content. */
    public static function withContentHash(string $externalId, string $contentHash): string
    {
        $identifier = $externalId . '#' . substr($contentHash, 0, 16);

        return strlen($identifier) <= 191 ? $identifier : 'sha256:' . hash('sha256', $identifier);
    }
}
