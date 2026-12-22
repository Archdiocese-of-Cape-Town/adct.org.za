<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Ocr;

use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Infra\Http\CallGate;
use ADCT\ParishIntake\Infra\Http\HttpClient;
use ADCT\ParishIntake\Infra\Http\HttpResponse;
use ADCT\ParishIntake\Infra\Http\ProviderUsage;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * The OCR.space adapter: the only class that sends a poster to a third party. No request without a key, no
 * upload of an unreadable or oversized file, one daily-cap unit per poster, the caller's timeout passed
 * through, and every failure returned as a result, never thrown. The key travels in a header only and is
 * never put in a reason, an exception or a debug view.
 * Not final: tests replace it with small in-memory fakes.
 */
class OcrSpaceProvider
{
    public const DEFAULT_ENDPOINT = 'https://api.ocr.space/parse/image';
    /** Named on the settings screen before anyone opts in. */
    public const PROVIDER_NAME = 'OCR.space';
    /** The free tier's 1 MB limit; larger posters are refused before upload rather than cost a cap unit. */
    public const DEFAULT_MAX_IMAGE_BYTES = 1024 * 1024;
    /** Keeps one noisy poster from pushing the event fields out of the text the parser reads. */
    public const MAX_TEXT_BYTES = 20000;

    private const BOUNDARY_PREFIX = '----ADCTParishIntakeOcr';
    private const MAX_API_KEY_LENGTH = 200;
    /** A larger reply is not a document read; refusing it protects the memory limit. */
    private const MAX_RESPONSE_BYTES = 65536;
    private const RATE_LIMIT_BACKOFF_SECONDS = 600;
    private const SERVER_ERROR_BACKOFF_SECONDS = 300;

    /** Held in a closure, which print_r/var_export/var_dump cannot walk, so no dump shows the key. */
    private readonly Closure $apiKey;

    public function __construct(
        string $apiKey,
        private readonly HttpClient $httpClient,
        private readonly CallGate $gate,
        private readonly int $maxImageBytes = self::DEFAULT_MAX_IMAGE_BYTES,
        private readonly string $endpoint = self::DEFAULT_ENDPOINT,
    ) {
        $this->apiKey = static fn (): string => $apiKey;
        if (! str_starts_with(strtolower($endpoint), 'https://')) {
            throw new InvalidArgumentException('The OCR endpoint must be an HTTPS URL.');
        }
        if (strlen($apiKey) > self::MAX_API_KEY_LENGTH) {
            throw new InvalidArgumentException('The OCR API key is not a valid key length.');
        }
        if ($maxImageBytes < 1) {
            throw new InvalidArgumentException('The OCR image size limit must be a positive number of bytes.');
        }
    }

    public function __debugInfo(): array
    {
        return ['provider' => 'ocr.space'];
    }

    /** False when no key is configured or the HTTP transport is missing. */
    public function isAvailable(): bool
    {
        return ($this->apiKey)() !== '' && $this->httpClient->isAvailable();
    }

    /** File checks run first, so a missing or oversized poster is reported as such and never spends a cap unit. */
    public function extractText(string $filePath, int $timeoutSeconds): OcrExtractionResult
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return OcrExtractionResult::failed('The stored poster could not be read, so it was not sent for OCR. It needs manual entry.');
        }
        $size = @filesize($filePath);
        if ($size === false) {
            return OcrExtractionResult::failed('The stored poster could not be measured, so it was not sent for OCR. It needs manual entry.');
        }
        if ($size > $this->maxImageBytes) {
            return OcrExtractionResult::skippedSize($size, $this->maxImageBytes);
        }
        if (($this->apiKey)() === '') {
            return OcrExtractionResult::notConfigured();
        }
        if (! $this->gate->reserve(self::PROVIDER_NAME)) {
            return OcrExtractionResult::rateLimited('The daily OCR limit has been reached, so the poster was not read. It needs manual entry.');
        }

        try {
            $boundary = self::BOUNDARY_PREFIX . bin2hex(random_bytes(12));
            $response = $this->httpClient->post(
                $this->endpoint,
                ['apikey' => ($this->apiKey)(), 'Content-Type' => 'multipart/form-data; boundary=' . $boundary],
                $this->buildBody($filePath, $boundary),
                $timeoutSeconds
            );
        } catch (RuntimeException $failure) {
            $this->gate->record($failure->getCode() === HttpClient::TIMED_OUT ? ProviderUsage::TIMEOUTS : ProviderUsage::FAILURES, self::PROVIDER_NAME);

            return OcrExtractionResult::failed('The OCR service did not reply in time, so the poster was not read. It needs manual entry.');
        }
        $result = $this->interpret($response);
        // ADR 0032: a refused or unreadable reply is a failure in the usage report; "no text" is an answer.
        if ($response->status === 429) {
            $this->gate->record(ProviderUsage::RATE_LIMITED, self::PROVIDER_NAME);
        } elseif ($result->status === OcrExtractionResult::STATUS_FAILED) {
            $this->gate->record(ProviderUsage::FAILURES, self::PROVIDER_NAME);
        }

        return $result;
    }

    private function interpret(HttpResponse $response): OcrExtractionResult
    {
        if ($response->status === 429) {
            $this->gate->backOff(self::RATE_LIMIT_BACKOFF_SECONDS);

            return OcrExtractionResult::rateLimited('The OCR service reports its daily limit has been reached. The poster needs manual entry.');
        }
        if ($response->status !== 200) {
            if ($response->status >= 500) {
                $this->gate->backOff(self::SERVER_ERROR_BACKOFF_SECONDS);
            }

            return OcrExtractionResult::failed(sprintf('The OCR service returned HTTP %d. The poster needs manual entry.', $response->status));
        }
        if (strlen($response->body) > self::MAX_RESPONSE_BYTES) {
            return OcrExtractionResult::failed('The OCR service sent an oversized reply. The poster needs manual entry.');
        }
        try {
            $decoded = json_decode($response->body, true, 8, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }
        if (! is_array($decoded)) {
            return OcrExtractionResult::failed('The OCR service sent an unreadable reply. The poster needs manual entry.');
        }
        // OCR.space reports most refusals as HTTP 200 with an error message.
        $error = $decoded['ErrorMessage'] ?? null;
        if (is_string($error) && trim($error) !== '') {
            return OcrExtractionResult::failed('The OCR service could not read the poster: '
                . self::trimTo(trim(preg_replace('/\s+/u', ' ', $error) ?? ''), 300));
        }
        $parsedText = $decoded['ParsedResults'][0]['ParsedText'] ?? null;
        // Line breaks are kept (a title usually sits above the date); trailing spaces and blank-line runs go.
        $text = is_string($parsedText) ? str_replace(["\r\n", "\r"], "\n", $parsedText) : '';
        $text = trim(preg_replace('/\n{3,}/u', "\n\n", preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text) ?? $text);

        return $text === '' ? OcrExtractionResult::noTextFound() : OcrExtractionResult::extracted(self::trimTo($text, self::MAX_TEXT_BYTES));
    }

    /** Cuts on a character boundary, so a multi-byte character is never split. */
    private static function trimTo(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($text, 0, $maxBytes, 'UTF-8');
        }
        $trimmed = substr($text, 0, $maxBytes);
        while ($trimmed !== '' && preg_match('//u', $trimmed) !== 1) {
            $trimmed = substr($trimmed, 0, -1);
        }

        return $trimmed;
    }

    /** The file part carries the base64 payload; the key is deliberately absent from the body. */
    private function buildBody(string $filePath, string $boundary): string
    {
        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            return '';
        }
        $body = '';
        $fields = ['language' => 'eng', 'isOverlayRequired' => 'false', 'detectOrientation' => 'true', 'scale' => 'true', 'OCREngine' => '2', 'isTable' => 'true'];
        foreach ($fields as $name => $value) {
            $body .= '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n" . $value . "\r\n";
        }
        // The parish's own filename goes to a third party, so it is reduced to a plain, capped name.
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filePath)) ?? '';

        return $body . '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="file"; filename="' . substr($name === '' ? 'poster.jpg' : $name, 0, 60) . "\"\r\n"
            . 'Content-Type: application/octet-stream' . "\r\n\r\n"
            . base64_encode($contents) . "\r\n"
            . '--' . $boundary . "--\r\n";
    }
}
