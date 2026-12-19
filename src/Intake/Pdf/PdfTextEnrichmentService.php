<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Pdf;

use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Core\Support\SystemStopwatch;
use Throwable;

/**
 * Appends a message's PDF text to its body. A failure never stops the email: it is recorded on
 * the attachment row and becomes an operator notice.
 */
final class PdfTextEnrichmentService
{
    /** Marks where the appended PDF text starts. */
    public const SECTION_HEADING = '--- Text from the attached PDF (not OCR) ---';

    /** PDFs read per message. Time is capped separately by the message budget; this caps operator work. */
    public const MAX_ATTACHMENTS_PER_MESSAGE = 5;

    public function __construct(
        private readonly AttachmentExtractionStore $store,
        private readonly PrinsFrankPdfTextExtractor $extractor,
        private readonly PrivateStorage $storage,
        private readonly ?PdfExtractionLimits $limits = null,
        private readonly ?SystemStopwatch $stopwatch = null,
    ) {
    }

    public function enrich(int $messageId, Message $message): PdfEnrichmentResult
    {
        // Text read on an earlier attempt (operator Reprocess, a retaken stale claim) is used again, so the
        // poster is not lost and the file is not opened twice.
        $sections = $this->storedSections($messageId);

        try {
            $attachments = $this->store->findPendingPdfsForMessage($messageId);
        } catch (Throwable) {
            $attachments = [];
        }

        $limits = $this->limits ?? PdfExtractionLimits::defaults();

        // One stopwatch for the whole message.
        $stopwatch = $this->stopwatch ?? new SystemStopwatch();

        $notices = [];

        foreach (array_slice($attachments, 0, self::MAX_ATTACHMENTS_PER_MESSAGE) as $attachment) {
            $remaining = $limits->messageTimeBudgetSeconds - $stopwatch->elapsedSeconds();

            if ($remaining <= 0) {
                // Budget spent: do not open another file.
                $this->record(
                    $attachment->id,
                    $attachment,
                    PdfExtractionResult::skippedTimeout(
                        $limits->maxPages,
                        $limits->messageTimeBudgetSeconds
                    ),
                    $notices
                );

                continue;
            }

            $result = $this->extract($attachment, $this->fileLimits($limits, $remaining));

            if ($result === null) {
                continue;
            }

            $this->record($attachment->id, $attachment, $result, $notices);

            if ($result->isExtracted()) {
                $sections[] = $attachment->filename . "\n" . $result->text;
            }
        }

        if ($sections === []) {
            return PdfEnrichmentResult::unchanged($message, $notices);
        }

        return PdfEnrichmentResult::enriched(
            $message->withBody($this->appendSections($message->getBody(), $sections)),
            $notices
        );
    }

    /** @return list<string> */
    private function storedSections(int $messageId): array
    {
        try {
            $sections = [];

            foreach ($this->store->findExtractedTextForMessage($messageId) as $stored) {
                $sections[] = $stored['filename'] . "\n" . $stored['text'];
            }

            return $sections;
        } catch (Throwable) {
            return [];
        }
    }

    /** The smaller of the per-file ceiling and the time left (rounded down). */
    private function fileLimits(PdfExtractionLimits $limits, float $remaining): PdfExtractionLimits
    {
        if ($remaining >= $limits->timeBudgetSeconds) {
            return $limits;
        }

        return new PdfExtractionLimits(
            $limits->maxBytes,
            $limits->maxPages,
            max(1, (int) floor($remaining)),
            $limits->messageTimeBudgetSeconds
        );
    }

    /** The extractor should not throw; the catch is defensive. */
    private function extract(StoredPdfAttachment $attachment, PdfExtractionLimits $limits): ?PdfExtractionResult
    {
        try {
            // Resolved by the storage adapter, not trusted.
            $path = $this->storage->resolveAttachmentPath($attachment->storagePath);

            return $this->extractor->extract($path, $limits);
        } catch (Throwable) {
            return PdfExtractionResult::failed('The attached PDF could not be read.');
        }
    }

    private function record(int $attachmentId, StoredPdfAttachment $attachment, PdfExtractionResult $result, array &$notices): void
    {
        try {
            $this->store->recordResult($attachmentId, $result);
        } catch (Throwable) {
            // The text is still usable even if the outcome could not be stored.
        }

        if ($result->needsManualAttention()) {
            $notices[] = new PdfExtractionNotice(
                $attachmentId,
                $attachment->filename,
                $result->noticeKey(),
                (string) $result->reason
            );
        }
    }

    /**
     * @param list<string> $sections
     */
    private function appendSections(string $body, array $sections): string
    {
        $trimmedBody = rtrim($body);

        return $trimmedBody . "\n\n" . self::SECTION_HEADING . "\n\n" . implode("\n\n", $sections);
    }
}
