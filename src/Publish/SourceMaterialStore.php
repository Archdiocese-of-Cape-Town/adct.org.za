<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Copies intake attachments into the media library on a person's request and records them in the event's
 * ordered source_attachment_ids meta (#172, ADR 0025).
 *
 * - The stored name is adct-source-<event>-<attachment>-<random>.<ext>, the extension from the declared
 *   MIME type; the parish's filename is only escaped display text.
 * - forEvent() reads the meta and nothing else, so unpromoted material has no route to a public page.
 * - No database handle: a transaction rollback cannot undo a file write.
 * Not final: unit tests subclass it with fakes.
 */
class SourceMaterialStore
{
    /** Registered as post meta by Events\EventPostType. */
    public const META_KEY = 'source_attachment_ids';

    /** @var array<string, string> */
    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** The intake storage cap, restated where the copy happens. */
    private const MAX_UPLOAD_BYTES = 20971520;

    private const FILENAME_LIMIT = 255;

    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly PrivateStorage $storage,
        private readonly ActorResolver $actorResolver,
        private readonly AuditLogRepository $audit
    ) {
    }

    public function promote(int $eventId, int $attachmentId, string $role): SourceAttachment
    {
        self::assertPositive($eventId, 'An event id must be positive.');
        self::assertPositive($attachmentId, 'An attachment id must be positive.');
        if (! in_array($role, SourceAttachment::ROLES, true)) {
            throw new DomainException('A source attachment needs a known role.');
        }

        $row = $this->attachments->findStoredById($attachmentId);
        if ($row === null) {
            throw new DomainException('That intake attachment does not exist.');
        }
        $mimeType = strtolower(trim((string) ($row['mime_type'] ?? '')));
        if (! isset(self::EXTENSIONS[$mimeType])) {
            throw new DomainException(sprintf(
                '%s cannot be published as source material.',
                $mimeType === '' ? 'An attachment of unknown type' : $mimeType
            ));
        }
        $storedPath = trim((string) ($row['storage_path'] ?? ''));
        if ($storedPath === '') {
            throw new DomainException('That intake attachment has no stored file to copy.');
        }

        $existing = $this->entries($eventId);
        $storedName = sprintf(
            'adct-source-%d-%d-%s.%s',
            $eventId,
            $attachmentId,
            bin2hex(random_bytes(8)),
            self::EXTENSIONS[$mimeType]
        );
        $filename = (string) ($row['filename'] ?? '');
        $copy = $this->copy($storedName, $mimeType, $storedPath, (int) ($row['size_bytes'] ?? 0), $filename);

        try {
            $source = new SourceAttachment($attachmentId, $copy['id'], $role, $filename);
            // One poster at a time: a second poster releases the first.
            $entries = array_values(array_filter(
                $existing,
                static fn (array $e): bool => (int) $e['media_id'] !== $source->mediaId
                    && ! ($source->isPoster() && $e['role'] === SourceAttachment::ROLE_POSTER)
            ));
            $entries[] = $source->toMetaEntry();
            $this->writeEntries($eventId, $entries);
            wp_update_post(['ID' => $source->mediaId, 'post_parent' => $eventId]);
            if ($source->isPoster()) {
                set_post_thumbnail($eventId, $source->mediaId);
            }
            $this->auditRow($eventId, $source, true, $storedName);
        } catch (Throwable $failure) {
            // Bytes with nothing pointing at them are the orphan the design forbids.
            $this->discard($copy['file']);
            throw $failure;
        }

        return $source;
    }

    public function remove(int $eventId, int $mediaId): void
    {
        self::assertPositive($eventId, 'An event id must be positive.');
        self::assertPositive($mediaId, 'A media library id must be positive.');

        $kept = [];
        $removed = null;
        foreach ($this->entries($eventId) as $entry) {
            if ($entry['media_id'] === $mediaId) {
                $removed = $entry;
            } else {
                $kept[] = $entry;
            }
        }
        if ($removed === null) {
            throw new DomainException('That item is not published with this event.');
        }

        $this->writeEntries($eventId, $kept);
        // Only the thumbnail still set is cleared: a hand-chosen featured image survives.
        if ($removed['role'] === SourceAttachment::ROLE_POSTER && get_post_thumbnail_id($eventId) === $mediaId) {
            delete_post_thumbnail($eventId);
        }
        // The library copy and file stay (ADR 0025): removal is a visibility change.
        $this->auditRow(
            $eventId,
            new SourceAttachment($removed['attachment_id'], $mediaId, $removed['role'], $removed['original_filename']),
            false,
            null
        );
    }

    public function forEvent(int $eventId): array
    {
        self::assertPositive($eventId, 'An event id must be positive.');

        return array_map(
            static fn (array $e): SourceAttachment => new SourceAttachment(
                $e['attachment_id'],
                $e['media_id'],
                $e['role'],
                $e['original_filename']
            ),
            $this->entries($eventId)
        );
    }

    /**
     * The sanitised meta entries. Hand-edited or older meta is skipped, never fatal to the event page.
     *
     * @return list<array{media_id: int, role: string, original_filename: string, attachment_id: int}>
     */
    public function entries(int $eventId): array
    {
        self::assertPositive($eventId, 'A post id must be positive.');
        $stored = get_post_meta($eventId, self::META_KEY, true);

        return is_array($stored) ? self::sanitise($stored) : [];
    }

    /** @param list<array<string, mixed>> $entries */
    private function writeEntries(int $eventId, array $entries): void
    {
        update_post_meta($eventId, self::META_KEY, self::sanitise($entries));
    }

    /** @return list<array{media_id: int, role: string, original_filename: string, attachment_id: int}> */
    private static function sanitise(array $entries): array
    {
        $clean = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $mediaId = self::positiveId($entry['media_id'] ?? null);
            $attachmentId = self::positiveId($entry['attachment_id'] ?? null);
            $role = $entry['role'] ?? null;
            $filename = $entry['original_filename'] ?? '';
            if ($mediaId === null || $attachmentId === null || ! is_string($filename)
                || ! is_string($role) || ! in_array($role, SourceAttachment::ROLES, true)) {
                continue;
            }
            $clean[] = [
                'media_id' => $mediaId,
                'role' => $role,
                'original_filename' => mb_substr($filename, 0, self::FILENAME_LIMIT),
                'attachment_id' => $attachmentId,
            ];
        }
        return $clean;
    }

    private static function positiveId(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }
        return (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Sideload the intake file under the generated name and register the attachment.
     *
     * @return array{id: int, file: string}
     * @throws DomainException when no copy was made; nothing is left behind
     */
    private function copy(string $storedName, string $mimeType, string $storedPath, int $size, string $parishFilename): array
    {
        try {
            $sourceFile = $this->storage->resolveAttachmentPath($storedPath);
        } catch (Throwable $failure) {
            throw new DomainException(
                sprintf('The stored intake file for this attachment is unavailable (%s).', $failure->getMessage()),
                0,
                $failure
            );
        }
        if (! is_file($sourceFile)) {
            throw new DomainException('The stored intake file for this attachment is unavailable.');
        }

        try {
            return $this->sideload($storedName, $sourceFile, $size > 0 ? $size : (int) (filesize($sourceFile) ?: 0), $mimeType);
        } catch (Throwable $failure) {
            // WordPress names the generated file; the parish's own name is what the reviewer recognises.
            throw new DomainException(
                sprintf(
                    'The source material could not be copied into the media library (%s).',
                    $failure->getMessage() . ($parishFilename === '' ? '' : ' (' . $parishFilename . ')')
                ),
                0,
                $failure
            );
        }
    }

    /** @return array{id: int, file: string} */
    private function sideload(string $name, string $sourceFile, int $size, string $mimeType): array
    {
        // WordPress deletes the file it sideloads, so it gets a second copy: the original must outlive a removal (ADR 0025).
        $working = tempnam(dirname($sourceFile), 'adct');
        if ($working === false || ! copy($sourceFile, $working)) {
            throw new RuntimeException('The stored file could not be read.');
        }
        // By reference in WordPress, so a variable, never an array literal.
        $upload = ['name' => $name, 'tmp_name' => $working, 'size' => $size, 'type' => $mimeType, 'error' => 0];
        // An explicit type so WordPress does not sniff a name, and no form: this is never a browser upload.
        try {
            $result = wp_handle_sideload($upload, ['test_type' => $mimeType, 'test_form' => false, 'test_size' => self::MAX_UPLOAD_BYTES]);
        } finally {
            if (is_file($working)) {
                unlink($working);
            }
        }
        if (isset($result['error'])) {
            throw new RuntimeException('The media library refused the copy: ' . (string) $result['error']);
        }
        $storedFile = (string) ($result['file'] ?? '');
        if ($storedFile === '' || ! is_file($storedFile)) {
            throw new RuntimeException('The copy did not produce a file.');
        }

        // post_parent stays 0 until the meta is written: the one cheap step to undo.
        $mediaId = wp_insert_attachment([
            'post_mime_type' => $mimeType,
            'post_title' => $name,
            'post_content' => '',
            'post_status' => 'inherit',
            'post_parent' => 0,
            'file' => $storedFile,
        ], $storedFile, 0, true);
        if (! is_int($mediaId) || $mediaId < 1) {
            if (is_file($storedFile)) {
                wp_delete_file($storedFile);
            }
            throw new RuntimeException('The media library did not accept the copied file.');
        }

        // Sizes and thumbnails for a poster; a PDF returns no metadata, which is still a success.
        $metadata = wp_generate_attachment_metadata($mediaId, $storedFile);
        if (is_array($metadata) && $metadata !== []) {
            wp_update_attachment_metadata($mediaId, $metadata);
        }

        return ['id' => $mediaId, 'file' => $storedFile];
    }

    /** Remove a copy whose record could not be written; a refusal is logged, not raised over the first failure. */
    private function discard(string $file): void
    {
        if ($file !== '' && is_file($file) && wp_delete_file($file) !== true) {
            error_log(sprintf('ADCT Parish Intake: could not remove the half-promoted copy at %s.', $file));
        }
    }

    private function auditRow(int $eventId, SourceAttachment $source, bool $promoted, ?string $storedName): void
    {
        $details = [
            'attachment_id' => $source->attachmentId,
            'media_id' => $source->mediaId,
            'role' => $source->role,
            'original_filename' => $source->originalFilename,
        ];
        if ($storedName !== null) {
            $details['stored_name'] = $storedName;
        }
        $this->audit->write(
            $this->actorResolver->actor(),
            $promoted ? AuditAction::SOURCE_MATERIAL_PROMOTED : AuditAction::SOURCE_MATERIAL_REMOVED,
            AuditSubjectType::EVENT,
            $eventId,
            $details
        );
    }

    private static function assertPositive(int $value, string $message): void
    {
        if ($value < 1) {
            throw new InvalidArgumentException($message);
        }
    }
}
