<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use InvalidArgumentException;

/**
 * The OCR outcome on each image attachment row. A skip is recorded like a success, or the next run would
 * offer the same poster to a paid third party again. Not final: tests replace it with small in-memory fakes.
 */
class ImageExtractionStore
{
    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<StoredImageAttachment> The message's images OCR could still read, oldest first. */
    public function findPendingImagesForMessage(int $messageId): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }
        $pending = [];
        foreach ($this->attachments->findPendingImagesForMessage($messageId) as $row) {
            $attachment = new StoredImageAttachment(
                (int) ($row['id'] ?? 0),
                (string) ($row['filename'] ?? ''),
                (string) ($row['storage_path'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($row['extraction_method'] ?? OcrExtractionResult::METHOD_NONE),
                (int) ($row['size_bytes'] ?? 0),
                (string) ($row['mime_type'] ?? ''),
            );
            if ($attachment->needsExtraction()) {
                $pending[] = $attachment;
            }
        }

        return $pending;
    }

    /**
     * The OCR text already read from this message's images (a retry reuses it, so nothing is paid for twice).
     *
     * @return list<array{filename: string, text: string}>
     */
    public function findExtractedTextForMessage(int $messageId): array
    {
        if ($messageId < 1) {
            throw new InvalidArgumentException('A message ID must be positive.');
        }
        $texts = [];
        foreach ($this->attachments->findExtractedTextByMessageIdAndMimeTypes($messageId, ['image/jpeg', 'image/png', 'image/webp']) as $row) {
            $text = (string) ($row['extracted_text'] ?? '');
            if ($text !== '') {
                $texts[] = ['filename' => (string) ($row['filename'] ?? ''), 'text' => $text];
            }
        }

        return $texts;
    }

    public function recordResult(int $attachmentId, OcrExtractionResult $result): void
    {
        if ($attachmentId < 1) {
            throw new InvalidArgumentException('An attachment ID must be positive.');
        }
        $this->attachments->update($attachmentId, [
            'extracted_text' => $result->isExtracted() ? $result->text : null,
            'extraction_method' => $result->method,
            'status' => $result->status,
            'updated_at' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }
}
