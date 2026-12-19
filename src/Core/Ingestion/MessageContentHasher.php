<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ingestion;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class MessageContentHasher
{
    /**
     * @param list<string> $attachmentHashes
     * @param string|null  $sender The sender address; with it (version 2) the same content from
     *                             another sender is not a duplicate.
     * @param string|null  $subject The subject; with it (version 3) two emails with the same body and
     *                             attachments but a different subject (a postponement notice over the same
     *                             poster) are not duplicates. A resend or re-delivery keeps its subject.
     */
    public function hash(string $body, array $attachmentHashes = [], ?string $sender = null, ?string $subject = null): string
    {
        foreach ($attachmentHashes as $attachmentHash) {
            if (preg_match('/\A[a-f0-9]{64}\z/i', $attachmentHash) !== 1) {
                throw new InvalidArgumentException('Every attachment hash must be a SHA-256 value.');
            }
        }

        sort($attachmentHashes, SORT_STRING);

        try {
            $canonical = [
                'version' => $subject !== null ? 3 : ($sender === null ? 1 : 2),
                'body' => $this->normalizeBody($body),
                'attachments' => array_values($attachmentHashes),
            ];

            if ($sender !== null) {
                $canonical['sender'] = strtolower(trim($sender));
            }

            if ($subject !== null) {
                $canonical['subject'] = $this->normalizeSubject($subject);
            }

            $canonicalContent = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new RuntimeException('The message content could not be encoded for de-duplication.', 0, $failure);
        }

        return hash('sha256', $canonicalContent);
    }

    /** Whitespace collapsed and case folded, so a re-delivery that only re-wraps the header still matches. */
    public function normalizeSubject(string $subject): string
    {
        $subject = preg_replace('/\s+/u', ' ', $subject) ?? $subject;

        return mb_strtolower(trim($subject), 'UTF-8');
    }

    public function normalizeBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[ \t\f\v]+/', ' ', $body) ?? $body;
        $body = preg_replace('/ *\n */', "\n", $body) ?? $body;
        $body = preg_replace('/\n{3,}/', "\n\n", $body) ?? $body;

        return trim($body);
    }
}
