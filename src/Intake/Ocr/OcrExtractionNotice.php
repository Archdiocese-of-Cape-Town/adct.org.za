<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

/** One poster that produced no usable text, and why. */
final readonly class OcrExtractionNotice
{
    public function __construct(
        public int $attachmentId,
        public string $filename,
        public string $noticeKey,
        public string $reason,
    ) {
    }
}
