<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ocr;

/**
 * The outcome of one OCR attempt on one poster; every failure is data, never an exception.
 * `status` and `method` are stored as-is, so they fit varchar(20) and varchar(32).
 */
final readonly class OcrExtractionResult
{
    /** Marks the appended text, so an operator checks a date that came out of a photograph. */
    public const SECTION_HEADING = '--- Text read from the attached poster (OCR) ---';

    public const METHOD_OCR_EXTERNAL = 'ocr_external';
    /** Reserved for the vision-model path (#14), so rows it writes stay readable. */
    public const METHOD_AI_VISION = 'ai_vision';
    public const METHOD_NONE = 'none';

    public const STATUS_EXTRACTED = 'extracted';
    public const STATUS_SKIPPED_SIZE = 'skipped_size';
    public const STATUS_SKIPPED_TYPE = 'skipped_type';
    public const STATUS_SKIPPED_TIMEOUT = 'skipped_timeout';
    /** A service rate limit, or the daily cap already spent. */
    public const STATUS_SKIPPED_RATE_LIMIT = 'skipped_rate_limit';
    /** No key, no file, or an error reply. */
    public const STATUS_FAILED = 'failed';
    public const STATUS_NO_TEXT = 'no_text';
    /** OCR is off or has no key, so nothing was sent. */
    public const STATUS_NOT_CONFIGURED = 'not_configured';

    private const NOTICE_KEYS = [
        self::STATUS_SKIPPED_SIZE => 'ocr_skipped_size',
        self::STATUS_SKIPPED_TYPE => 'ocr_skipped_type',
        self::STATUS_SKIPPED_TIMEOUT => 'ocr_skipped_timeout',
        self::STATUS_SKIPPED_RATE_LIMIT => 'ocr_rate_limited',
        self::STATUS_NO_TEXT => 'ocr_no_text',
        self::STATUS_NOT_CONFIGURED => 'ocr_not_configured',
        self::STATUS_FAILED => 'ocr_failed',
    ];

    private function __construct(
        public string $status,
        public string $method,
        public string $text,
        public ?string $reason = null,
    ) {
    }

    public static function extracted(string $text, string $method = self::METHOD_OCR_EXTERNAL): self
    {
        return new self(self::STATUS_EXTRACTED, $method, $text);
    }

    public static function skippedSize(int $sizeBytes, int $maxBytes): self
    {
        return self::unread(self::STATUS_SKIPPED_SIZE, sprintf('The poster is %s and the limit is %s.', self::humanBytes($sizeBytes), self::humanBytes($maxBytes)));
    }

    public static function skippedType(string $mimeType): self
    {
        return self::unread(self::STATUS_SKIPPED_TYPE, sprintf('OCR is not offered a %s attachment.', $mimeType === '' ? 'unknown' : $mimeType));
    }

    public static function skippedTimeout(int $timeoutSeconds): self
    {
        return self::unread(self::STATUS_SKIPPED_TIMEOUT, sprintf('Reading the poster took longer than the %d second budget.', $timeoutSeconds));
    }

    public static function rateLimited(string $reason): self
    {
        return self::unread(self::STATUS_SKIPPED_RATE_LIMIT, $reason);
    }

    public static function noTextFound(): self
    {
        return self::unread(self::STATUS_NO_TEXT, 'No words could be read from the poster. It needs manual entry.');
    }

    public static function notConfigured(): self
    {
        return self::unread(self::STATUS_NOT_CONFIGURED, 'OCR is not set up, so the poster was not read. It needs manual entry.');
    }

    public static function failed(string $reason): self
    {
        return self::unread(self::STATUS_FAILED, $reason);
    }

    public function isExtracted(): bool
    {
        return $this->status === self::STATUS_EXTRACTED;
    }

    /** True when an operator needs to know that this poster produced nothing. */
    public function needsManualAttention(): bool
    {
        return ! $this->isExtracted();
    }

    /** The note key that surfaces this outcome on the Manual parser screen. */
    public function noticeKey(): string
    {
        return self::NOTICE_KEYS[$this->status] ?? 'ocr_extracted';
    }

    private static function unread(string $status, string $reason): self
    {
        return new self($status, self::METHOD_NONE, '', $reason);
    }

    private static function humanBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => sprintf('%d MB', intdiv($bytes, 1048576)),
            $bytes >= 1024 => sprintf('%d kB', intdiv($bytes, 1024)),
            default => sprintf('%d bytes', $bytes),
        };
    }
}
