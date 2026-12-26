<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ingestion;

final readonly class RawEmailAttachment
{
    public function __construct(
        public string $filename,
        public string $mimeType,
        public string $content,
        /** Shown inside the email's text, where signature logos live, rather than attached as a file. */
        public bool $pasted = false
    ) {
    }
}
