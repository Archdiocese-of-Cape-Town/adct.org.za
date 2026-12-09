<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

use ADCT\ParishIntake\Core\Parsing\Input\Message;

/** The message after OCR enrichment, plus anything the operator should know. */
final readonly class OcrEnrichmentResult
{
    /** @param list<OcrExtractionNotice> $notices */
    public function __construct(
        public Message $message,
        public bool $enriched = false,
        public array $notices = [],
    ) {
    }
}
