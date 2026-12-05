<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Core\Attachments\CandidateSourceImageResolver;
use ADCT\ParishIntake\Core\Attachments\PreviewableImage;
use ADCT\ParishIntake\Core\Ports\PreviewableImageRepositoryInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use Throwable;

/**
 * Streams the poster behind an action-token page (ADR 0018). The token is the authorisation, the image must
 * come from the token's own candidate, and reading it never consumes the token.
 */
final class ActionTokenImageEndpoint
{
    public const IMAGE_PARAM = 'adct_token_image';

    private const CONTENT_SECURITY_POLICY = "default-src 'none'; img-src 'self'; style-src 'self' 'unsafe-inline'";

    public function __construct(
        private readonly ActionTokenService $tokens,
        private readonly CandidateSourceImageResolver $resolver,
        private readonly PreviewableImageRepositoryInterface $images,
        private readonly PrivateStorage $storage
    ) {
    }

    /** The image id this request asks for, or 0. */
    public static function requestedAttachmentId(): int
    {
        $raw = $_GET[self::IMAGE_PARAM] ?? null;

        if (! is_string($raw) || preg_match('/\A[0-9]{1,18}\z/', $raw) !== 1) {
            return 0;
        }

        return (int) $raw;
    }

    public function allowedImage(string $token, int $attachmentId): ?PreviewableImage
    {
        if ($attachmentId < 1) {
            return null;
        }

        $image = $this->imageForToken($token);

        return $image !== null && $image->attachmentId === $attachmentId ? $image : null;
    }

    /**
     * The image of the token's own candidate, in exactly the states its preview page shows: a live token, or a
     * used (unexpired) approve/reject token whose approver revisits the page.
     */
    public function imageForToken(string $token): ?PreviewableImage
    {
        if ($token === '') {
            return null;
        }

        try {
            $inspection = $this->tokens->inspect($token);
        } catch (Throwable) {
            return null;
        }

        $binding = $inspection->binding;
        $viewable = $binding !== null && match ($inspection->status) {
            ActionTokenStatus::VALID => true,
            ActionTokenStatus::USED => in_array(
                $binding->purpose,
                [ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT],
                true
            ),
            default => false,
        };

        if (! $viewable) {
            return null;
        }

        $source = $this->resolver->forBinding($binding);

        return $source === null ? null : $this->images->findById($source->attachmentId);
    }

    public function resolvePath(PreviewableImage $image): ?string
    {
        try {
            return $this->storage->resolveAttachmentPath($image->storageName);
        } catch (Throwable) {
            return null;
        }
    }

    public function send(PreviewableImage $image, string $path): never
    {
        if (! headers_sent()) {
            nocache_headers();
            header('Content-Type: ' . $image->mimeType);
            header('Content-Disposition: inline; filename="poster-' . $this->safeSuffix($image) . '"');
            header('Content-Security-Policy: ' . self::CONTENT_SECURITY_POLICY);
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . (string) (filesize($path) ?: 0));
        }

        readfile($path);
        exit;
    }

    private function safeSuffix(PreviewableImage $image): string
    {
        return match ($image->mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'img',
        };
    }
}
