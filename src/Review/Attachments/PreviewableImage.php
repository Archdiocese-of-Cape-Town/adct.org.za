<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Attachments;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use InvalidArgumentException;
use Throwable;

/**
 * A stored inbound image a browser can display and client-side OCR can read (ADR 0018).
 * PDF goes through server-side extraction; HEIC/HEIF are stored but no browser renders them.
 */
final class PreviewableImage
{
    /** Mirrors the attachment storage cap, so an oversized row is never streamed. */
    public const MAX_SIZE_BYTES = 15 * 1024 * 1024;
    /** Only the random 64-hex names this plugin writes, so a crafted row cannot point anywhere else. */
    private const STORAGE_NAME_PATTERN = '/\A[a-f0-9]{64}\.(?:jpg|png|webp)\z/';
    private const MIME_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    /** Not posters: refused files, which have no stored copy, and likely logos, which staff can still download. */
    private const SKIPPED = [
        AttachmentStoragePolicy::STATUS_SKIPPED_SIZE,
        AttachmentStoragePolicy::STATUS_SKIPPED_TYPE,
        AttachmentStoragePolicy::STATUS_SKIPPED_SIGNATURE,
        AttachmentStoragePolicy::STATUS_LIKELY_LOGO,
    ];
    private const CONTENT_SECURITY_POLICY = "default-src 'none'; img-src 'self'; style-src 'self' 'unsafe-inline'";

    public readonly string $mimeType;

    public function __construct(
        public readonly int $attachmentId,
        /** 0 for a poster uploaded on My events, which has no email (ADR 0037). */
        public readonly int $messageId,
        public readonly string $filename,
        public readonly string $storageName,
        string $mimeType,
        public readonly int $sizeBytes
    ) {
        if ($attachmentId < 1 || $messageId < 0) {
            throw new InvalidArgumentException('The previewable image identifiers are invalid.');
        }
        if (preg_match(self::STORAGE_NAME_PATTERN, $storageName) !== 1) {
            throw new InvalidArgumentException('The previewable image storage name is invalid.');
        }
        $expected = self::MIME_TYPES[strtolower(pathinfo($storageName, PATHINFO_EXTENSION))] ?? null;
        if ($expected === null || strtolower(trim($mimeType)) !== $expected) {
            throw new InvalidArgumentException('The previewable image MIME type is not a browser-readable image.');
        }
        if ($sizeBytes < 1 || $sizeBytes > self::MAX_SIZE_BYTES) {
            throw new InvalidArgumentException('The previewable image size is outside the permitted range.');
        }
        $this->mimeType = $expected;
    }

    /** @param array<string, mixed> $row An attachment row; null when it is not a stored, browser-readable image. */
    public static function fromRow(array $row): ?self
    {
        if (in_array((string) ($row['status'] ?? ''), self::SKIPPED, true)) {
            return null;
        }
        try {
            return new self(
                (int) ($row['id'] ?? 0),
                (int) ($row['message_id'] ?? -1),
                (string) ($row['filename'] ?? ''),
                (string) ($row['storage_path'] ?? ''),
                (string) ($row['mime_type'] ?? ''),
                (int) ($row['size_bytes'] ?? 0)
            );
        } catch (Throwable) {
            return null;
        }
    }

    /** Uploaded on My events with its event, so approving the event publishes it too (ADR 0037). */
    public function goesLiveWithItsEvent(): bool
    {
        return $this->messageId === 0;
    }

    /** Streams the file inline, uncached (posters can carry personal details), as an image that can never run script. */
    public function send(string $path, string $filenamePrefix): never
    {
        if (! headers_sent()) {
            nocache_headers();
            header('Content-Type: ' . $this->mimeType);
            header('Content-Disposition: inline; filename="' . $filenamePrefix . '-' . array_search($this->mimeType, self::MIME_TYPES, true) . '"');
            header('Content-Security-Policy: ' . self::CONTENT_SECURITY_POLICY);
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . (string) (filesize($path) ?: 0));
        }
        readfile($path);
        exit;
    }
}
