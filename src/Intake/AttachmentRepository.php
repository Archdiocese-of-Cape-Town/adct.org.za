<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Infra\Database\AbstractRepository;
use InvalidArgumentException;

/** Attachment rows. Not final: unit tests subclass it with fakes. */
class AttachmentRepository extends AbstractRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_attachments';

    protected const FIELD_FORMATS = [
        'message_id' => '%d',
        'candidate_id' => '%d',
        'filename' => '%s',
        'mime_type' => '%s',
        'size_bytes' => '%d',
        'storage_path' => '%s',
        'content_hash' => '%s',
        'extracted_text' => '%s',
        'extraction_method' => '%s',
        'status' => '%s',
        'created_at' => '%s',
        'updated_at' => '%s',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function findByMessageIdAndMimeType(int $messageId, string $mimeType): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, filename, mime_type, size_bytes, storage_path, extraction_method, status '
            . 'FROM ' . $this->tableName()
            . ' WHERE message_id = %d AND mime_type = %s ORDER BY id ASC',
            $messageId,
            $mimeType
        ));
    }

    /**
     * The text already extracted from a message's attachments of the given types, oldest first. Read when a
     * message is processed again, so a retry parses the poster's text without reading (or paying for) it twice.
     *
     * @param list<string> $mimeTypes
     * @return list<array<string, mixed>> Rows of `id`, `filename` and `extracted_text`.
     */
    public function findExtractedTextByMessageIdAndMimeTypes(int $messageId, array $mimeTypes): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }

        if ($mimeTypes === []) {
            return [];
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, filename, extracted_text FROM ' . $this->tableName()
            . ' WHERE message_id = %d AND status = %s'
            . ' AND mime_type IN (' . implode(', ', array_fill(0, count($mimeTypes), '%s')) . ')'
            . ' AND extracted_text IS NOT NULL AND extracted_text <> %s'
            . ' ORDER BY id ASC',
            ...array_merge(
                [$messageId, PdfExtractionResult::STATUS_EXTRACTED],
                array_values($mimeTypes),
                ['']
            )
        ));
    }

    /**
     * One attachment by ID for the download handler, without `extracted_text`.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('An attachment ID must be positive.');
        }

        return $this->fetchRow($this->database->prepare(
            'SELECT id, message_id, candidate_id, filename, mime_type, size_bytes, storage_path, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE id = %d',
            $id
        ));
    }

    /**
     * A message's attachments in arrival order, without `extracted_text` (it can be the whole document).
     *
     * @return list<array<string, mixed>>
     */
    public function findByMessageId(int $messageId): array
    {
        if ($messageId < 1) {
        throw new InvalidArgumentException('A message ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
        'SELECT id, filename, mime_type, size_bytes, storage_path, extraction_method, status'
        . ' FROM ' . $this->tableName()
        . ' WHERE message_id = %d ORDER BY id ASC',
        $messageId
        ));
    }

    /**
     * The poster uploaded with a My events submission (ADR 0037): such a row has message_id 0 and names its
     * candidate instead. Emailed attachments never match, even for a candidate parsed from their message.
     *
     * @return list<array<string, mixed>>
     */
    public function findUploadedForCandidate(int $candidateId): array
    {
        if ($candidateId < 1) {
            throw new InvalidArgumentException('A candidate ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, message_id, candidate_id, filename, mime_type, size_bytes, storage_path, extraction_method, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE candidate_id = %d AND message_id = 0 ORDER BY id ASC',
            $candidateId
        ));
    }

    /**
     * Recent PDFs with no usable text, for the Manual parser screen.
     *
     * @return list<array{filename: string, status: string, updated_at: string}>
     */
    public function findRecentUnreadablePdfs(int $limit = 5): array
    {
        // Placeholders are built from the list so they cannot drift from it (#181).
        $unreadableStatuses = [
            PdfExtractionResult::STATUS_NO_TEXT_LAYER,
            PdfExtractionResult::STATUS_SKIPPED_SIZE,
            PdfExtractionResult::STATUS_SKIPPED_PAGE_LIMIT,
            PdfExtractionResult::STATUS_SKIPPED_TIMEOUT,
            PdfExtractionResult::STATUS_FAILED,
        ];

        return $this->fetchRows($this->database->prepare(
            'SELECT filename, status, updated_at FROM ' . $this->tableName()
            . ' WHERE mime_type = %s AND status IN ('
            . implode(', ', array_fill(0, count($unreadableStatuses), '%s'))
            . ')'
            . ' ORDER BY id DESC LIMIT %d',
            ...array_merge(
            [PdfExtractionResult::MIME_TYPE],
            array_values($unreadableStatuses),
            [max(1, min(50, $limit))]
            )
        ));
    }

    /**
     * A message's images OCR has not tried yet (`none`/`pending`), oldest first, so nothing is re-sent.
     *
     * @return list<array<string, mixed>>
     */
    public function findPendingImagesForMessage(int $messageId): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, filename, mime_type, size_bytes, storage_path, extraction_method, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE message_id = %d AND mime_type IN (%s, %s, %s)'
            . ' AND extraction_method = %s AND status = %s'
            . ' AND storage_path IS NOT NULL AND storage_path <> %s'
            . ' ORDER BY id ASC',
            $messageId,
            'image/jpeg',
            'image/png',
            'image/webp',
            OcrExtractionResult::METHOD_NONE,
            'pending',
            ''
        ));
    }

    /**
     * Recent images with no readable text, for the Manual parser screen.
     *
     * @return list<array{filename: string, status: string, updated_at: string}>
     */
    public function findRecentUnreadableImages(int $limit = 5): array
    {
        // Placeholders are built from the list (#181).
        $unreadableStatuses = [
            OcrExtractionResult::STATUS_NO_TEXT,
            OcrExtractionResult::STATUS_SKIPPED_SIZE,
            OcrExtractionResult::STATUS_SKIPPED_TIMEOUT,
            OcrExtractionResult::STATUS_SKIPPED_RATE_LIMIT,
            OcrExtractionResult::STATUS_NOT_CONFIGURED,
            OcrExtractionResult::STATUS_FAILED,
        ];

        return $this->fetchRows($this->database->prepare(
            'SELECT filename, status, updated_at FROM ' . $this->tableName()
            . ' WHERE mime_type IN (%s, %s, %s) AND status IN ('
            . implode(', ', array_fill(0, count($unreadableStatuses), '%s'))
            . ')'
            . ' ORDER BY id DESC LIMIT %d',
            ...array_merge(
                ['image/jpeg', 'image/png', 'image/webp'],
                array_values($unreadableStatuses),
                [max(1, min(50, $limit))]
            )
        ));
    }

    /**
     * Recent browser-readable images other than likely logos, for client-side OCR on the Manual parser screen (ADR 0018).
     *
     * @return list<array<string, mixed>>
     */
    public function findRecentImages(int $limit = 5): array
    {
        return $this->fetchRows($this->database->prepare(
            'SELECT id, message_id, filename, mime_type, size_bytes, storage_path, updated_at FROM '
            . $this->tableName()
            . ' WHERE mime_type IN (%s, %s, %s) AND storage_path IS NOT NULL AND storage_path <> %s'
            . ' AND status <> %s ORDER BY id DESC LIMIT %d',
            'image/jpeg',
            'image/png',
            'image/webp',
            '',
            AttachmentStoragePolicy::STATUS_LIKELY_LOGO,
            max(1, min(50, $limit))
        ));
    }

    /**
     * One stored attachment by ID, for the ADR 0018 image endpoints.
     *
     * @return array<string, mixed>|null
     */
    public function findStoredById(int $attachmentId): ?array
    {
        if ($attachmentId < 1) {
            throw new InvalidArgumentException('An attachment ID must be positive.');
        }

        $rows = $this->fetchRows($this->database->prepare(
            'SELECT id, message_id, filename, mime_type, size_bytes, storage_path, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE id = %d',
            $attachmentId
        ));

        return $rows[0] ?? null;
    }

    /**
     * The stored, browser-readable images of one message, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function findStoredImagesForMessage(int $messageId): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, message_id, filename, mime_type, size_bytes, storage_path, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE message_id = %d AND mime_type IN (%s, %s, %s)'
            . ' AND storage_path IS NOT NULL AND storage_path <> %s'
            . ' ORDER BY id ASC',
            $messageId,
            'image/jpeg',
            'image/png',
            'image/webp',
            ''
        ));
    }

    /**
     * A message's attachments that may be promoted as source material (#172), oldest first.
     * The four types are literal so a wider storage allowlist cannot widen publishing; HEIC/HEIF are left out (no browser renders them).
     *
     * @return list<array<string, mixed>>
     */
    public function findPromotableForMessage(int $messageId): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }

        return $this->fetchRows($this->database->prepare(
            'SELECT id, message_id, filename, mime_type, size_bytes, storage_path, status'
            . ' FROM ' . $this->tableName()
            . ' WHERE message_id = %d AND mime_type IN (%s, %s, %s, %s)'
            . ' AND storage_path IS NOT NULL AND storage_path <> %s'
            . ' ORDER BY id ASC',
            $messageId,
            'image/jpeg',
            'image/png',
            'image/webp',
            PdfExtractionResult::MIME_TYPE,
            ''
        ));
    }
}
