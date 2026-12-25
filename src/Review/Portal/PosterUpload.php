<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Portal;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Core\Ingestion\RawEmailAttachment;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use Throwable;

/**
 * The poster sent with a new event on My events (ADR 0037). It passes the same size, type and signature rules
 * as an emailed attachment and is kept in the same private store; nothing here can make it public. The type is
 * read from the bytes, never from the browser. Not final: tests replace it with an in-memory fake.
 */
class PosterUpload
{
    public const FIELD = 'poster';
    /** A larger picture could exhaust PHP's memory when WordPress makes its sizes; phones and A3 scans are well below. */
    private const MAX_PIXELS = 40_000_000;
    public const ACCEPT = 'image/jpeg,image/png,image/webp';

    public function __construct(
        private readonly PrivateStorage $storage,
        private readonly AttachmentStoragePolicy $policy = new AttachmentStoragePolicy()
    ) {
    }

    /** The smaller of the intake cap and what this server accepts. */
    public function maxBytes(): int
    {
        $server = (int) wp_max_upload_size();

        return $server > 0 ? min(AttachmentStoragePolicy::MAX_ATTACHMENT_SIZE_BYTES, $server) : AttachmentStoragePolicy::MAX_ATTACHMENT_SIZE_BYTES;
    }

    /** The checked poster, null when none was chosen, or the sentence to show beside the field. */
    public function read(): PreparedEmailAttachment|string|null
    {
        $file = $_FILES[self::FIELD] ?? null;
        $error = is_array($file) ? ($file['error'] ?? null) : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $this->tooLarge();
        }
        $path = is_array($file) && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if ($error !== UPLOAD_ERR_OK || $path === '' || ! is_uploaded_file($path)) {
            return __('The poster did not arrive completely. Please choose it again.', 'adct-parish-intake');
        }
        if ((int) filesize($path) > $this->maxBytes()) {
            return $this->tooLarge();
        }
        // Reads the header only; a file that is not a picture gives false. Silenced: a damaged one also raises a notice.
        $image = @getimagesize($path);
        if (is_array($image) && $image[0] * $image[1] > self::MAX_PIXELS) {
            return __('The poster has too many pixels. Please save a smaller version of the picture and choose that.', 'adct-parish-intake');
        }
        $mimeType = is_array($image) && $image[0] > 0 && $image[1] > 0 ? (string) $image['mime'] : '';
        $content = in_array($mimeType, explode(',', self::ACCEPT), true) ? file_get_contents($path) : false;
        $prepared = is_string($content)
            ? $this->policy->prepare(new RawEmailAttachment(is_string($file['name'] ?? null) ? $file['name'] : '', $mimeType, $content))
            : null;
        if ($prepared === null || $prepared->status !== AttachmentStoragePolicy::STATUS_PENDING) {
            return __('The poster must be a JPG, PNG or WebP picture. If yours is a PDF or Word file, save it as a picture first, or email it instead.', 'adct-parish-intake');
        }

        return $prepared;
    }

    /**
     * Writes the file and returns its attachment row, without the candidate it belongs to.
     *
     * @return array<string, mixed>
     */
    public function store(PreparedEmailAttachment $poster): array
    {
        return [
            'filename' => $poster->filename,
            'mime_type' => $poster->mimeType,
            'size_bytes' => $poster->sizeBytes,
            'storage_path' => $this->storage->storeAttachment($poster->content, (string) $poster->extension),
            'content_hash' => $poster->contentHash,
            'extraction_method' => 'none',
            'status' => $poster->status,
        ];
    }

    /** @param array<string, mixed> $row the file of a submission that was not saved */
    public function discard(array $row): void
    {
        try {
            $this->storage->delete((string) ($row['storage_path'] ?? ''));
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] An unsaved poster could not be removed (' . get_class($failure) . ').');
        }
    }

    public function tooLarge(): string
    {
        /* translators: %d: size in megabytes. */
        return sprintf(__('The poster is too large. Please choose a picture smaller than %d MB.', 'adct-parish-intake'), $this->maxMegabytes());
    }

    public function maxMegabytes(): int
    {
        return max(1, intdiv($this->maxBytes(), 1024 * 1024));
    }
}
