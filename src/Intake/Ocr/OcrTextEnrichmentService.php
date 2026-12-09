<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

use ADCT\ParishIntake\Core\Ocr\OcrExtractionLimits;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Ports\InboundMailStorageReaderInterface;
use ADCT\ParishIntake\Core\Ports\StopwatchInterface;
use ADCT\ParishIntake\Core\Support\SystemStopwatch;
use Closure;
use Throwable;

/**
 * Appends the words read from a message's poster images to its body (ADR 0021). OCR only ever adds: every
 * failure is recorded on the attachment row and turned into a notice, never into a failed message.
 */
final class OcrTextEnrichmentService
{
    public const SECTION_HEADING = OcrExtractionResult::SECTION_HEADING;
    /** Stops a mail with a hundred photos queueing a hundred paid calls; time is capped separately. */
    public const MAX_IMAGES_PER_MESSAGE = 3;

    private const OCR_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @var Closure(): ?OcrSpaceProvider */
    private readonly Closure $provider;

    /**
     * @param OcrSpaceProvider|Closure(): ?OcrSpaceProvider $provider Resolved per message, so the opt-in and
     *        the key are read when a poster arrives; null means the operator has not opted in.
     */
    public function __construct(
        private readonly ImageExtractionStore $store,
        OcrSpaceProvider|Closure $provider,
        private readonly InboundMailStorageReaderInterface $storage,
        private readonly ?OcrExtractionLimits $limits = null,
        private readonly ?StopwatchInterface $stopwatch = null,
    ) {
        $this->provider = $provider instanceof Closure ? $provider : static fn (): OcrSpaceProvider => $provider;
    }

    public function enrich(int $messageId, Message $message): OcrEnrichmentResult
    {
        try {
            $attachments = array_values(array_filter(
                $this->store->findPendingImagesForMessage($messageId),
                static fn (StoredImageAttachment $attachment): bool => $attachment->needsExtraction()
            ));
        } catch (Throwable) {
            return new OcrEnrichmentResult($message);
        }
        if ($attachments === []) {
            return new OcrEnrichmentResult($message);
        }

        try {
            $provider = ($this->provider)();
        } catch (Throwable) {
            $provider = false; // an unreadable setting degrades to "not configured", never to a failed message
        }
        // Opted out: nothing read, sent or recorded, so the poster can still be read once OCR is turned on.
        if ($provider === null) {
            return new OcrEnrichmentResult($message);
        }
        if ($provider === false || ! $provider->isAvailable()) {
            $result = OcrExtractionResult::notConfigured();

            return new OcrEnrichmentResult($message, false, [
                new OcrExtractionNotice($attachments[0]->id, $attachments[0]->filename, $result->noticeKey(), (string) $result->reason),
            ]);
        }

        $limits = $this->limits ?? OcrExtractionLimits::defaults();
        // One stopwatch for the whole message, so time spent on one poster counts against the next.
        $stopwatch = $this->stopwatch ?? new SystemStopwatch();
        $sections = [];
        $notices = [];
        foreach (array_slice($attachments, 0, self::MAX_IMAGES_PER_MESSAGE) as $attachment) {
            $remaining = $limits->messageTimeBudgetSeconds - $stopwatch->elapsedSeconds();
            // Once spent, another call could hang for the whole per-poster ceiling; recorded so it is not resent.
            $result = $remaining <= 0
                ? OcrExtractionResult::skippedTimeout($limits->timeoutSeconds)
                : $this->read($provider, $attachment, $limits, $remaining);
            try {
                $this->store->recordResult($attachment->id, $result);
            } catch (Throwable) {
                // The text is still usable even if the outcome could not be stored.
            }
            if ($result->isExtracted()) {
                $sections[] = $attachment->filename . "\n" . $result->text;
            } else {
                $notices[] = new OcrExtractionNotice($attachment->id, $attachment->filename, $result->noticeKey(), (string) $result->reason);
            }
        }
        if ($sections === []) {
            return new OcrEnrichmentResult($message, false, $notices);
        }

        $body = rtrim($message->getBody()) . "\n\n" . self::SECTION_HEADING . "\n\n" . implode("\n\n", $sections);

        return new OcrEnrichmentResult($message->withBody($body), true, $notices);
    }

    private function read(OcrSpaceProvider $provider, StoredImageAttachment $attachment, OcrExtractionLimits $limits, float $remaining): OcrExtractionResult
    {
        if (! in_array($attachment->mimeType, self::OCR_MIME_TYPES, true)) {
            return OcrExtractionResult::skippedType($attachment->mimeType);
        }
        if ($attachment->sizeBytes > $limits->maxBytes) {
            return OcrExtractionResult::skippedSize($attachment->sizeBytes, $limits->maxBytes);
        }
        try {
            // The smaller of the per-poster ceiling and the time left, rounded down so it never overruns.
            $timeout = $remaining >= $limits->timeoutSeconds ? $limits->timeoutSeconds : max(1, (int) floor($remaining));

            return $provider->extractText($this->storage->resolveAttachmentPath($attachment->storagePath), $timeout);
        } catch (Throwable) {
            // Generic on purpose: an exception message could carry anything, and this reaches an admin screen.
            return OcrExtractionResult::failed('The poster could not be read by the OCR service.');
        }
    }
}
