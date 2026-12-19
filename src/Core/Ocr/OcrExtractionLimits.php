<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ocr;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use InvalidArgumentException;

/** The hard limits on poster OCR: it is the only part of ingestion that leaves the host. */
final readonly class OcrExtractionLimits
{
    /** Repeats the storage cap, so the adapter is safe if called directly. */
    public const DEFAULT_MAX_BYTES = AttachmentStoragePolicy::MAX_ATTACHMENT_SIZE_BYTES;
    /** One network call; the shared host gives 90 s and the processing job about 60. */
    public const DEFAULT_TIMEOUT_SECONDS = 20;
    /** All OCR for one message; posters left when it is spent are recorded as timed out. */
    public const DEFAULT_MESSAGE_TIME_BUDGET_SECONDS = 30;

    public function __construct(
        public int $maxBytes = self::DEFAULT_MAX_BYTES,
        public int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        public int $messageTimeBudgetSeconds = self::DEFAULT_MESSAGE_TIME_BUDGET_SECONDS,
    ) {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('The OCR size limit must be a positive number of bytes.');
        }
        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('The OCR timeout must be at least one second.');
        }
        if ($messageTimeBudgetSeconds < $timeoutSeconds) {
            throw new InvalidArgumentException('The message OCR budget must be at least as long as the budget for one poster.');
        }
    }

    public static function defaults(): self
    {
        return new self();
    }
}
