<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use DomainException;

/**
 * One promoted piece of an event's source material (#172, ADR 0025). Only promoted material has an object.
 * originalFilename is parish-supplied: display text escaped on render, never a path.
 */
final class SourceAttachment
{
    public const ROLE_POSTER = 'poster';
    public const ROLE_BULLETIN = 'bulletin';
    public const ROLE_DOCUMENT = 'document';

    /** @var list<string> */
    public const ROLES = [self::ROLE_POSTER, self::ROLE_BULLETIN, self::ROLE_DOCUMENT];

    /**
     * Promotable types and their default role. Narrower than storage: no browser renders HEIC/HEIF.
     *
     * @var array<string, string>
     */
    public const PROMOTABLE_MIME_TYPES = [
        'application/pdf' => self::ROLE_BULLETIN,
        'image/jpeg' => self::ROLE_POSTER,
        'image/png' => self::ROLE_POSTER,
        'image/webp' => self::ROLE_POSTER,
    ];

    public function __construct(
        public readonly int $attachmentId,
        public readonly int $mediaId,
        public readonly string $role,
        public readonly string $originalFilename
    ) {
        if ($attachmentId < 1) {
            throw new DomainException('A source attachment needs an intake attachment id.');
        }
        if ($mediaId < 1) {
            throw new DomainException('A source attachment needs a media library id.');
        }
        if (! in_array($role, self::ROLES, true)) {
            throw new DomainException('A source attachment needs a known role.');
        }
    }

    public function isPoster(): bool
    {
        return $this->role === self::ROLE_POSTER;
    }

    public static function isPromotableMimeType(string $mimeType): bool
    {
        return isset(self::PROMOTABLE_MIME_TYPES[strtolower(trim($mimeType))]);
    }

    public static function defaultRoleFor(string $mimeType): string
    {
        return self::PROMOTABLE_MIME_TYPES[strtolower(trim($mimeType))] ?? self::ROLE_DOCUMENT;
    }

    /** @return array{media_id: int, role: string, original_filename: string, attachment_id: int} */
    public function toMetaEntry(): array
    {
        return [
            'media_id' => $this->mediaId,
            'role' => $this->role,
            'original_filename' => $this->originalFilename,
            'attachment_id' => $this->attachmentId,
        ];
    }
}
