<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Attachments;

use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use Throwable;

/**
 * Streams the poster behind an action-token page (ADR 0018). The token is the authorisation, the image must
 * come from the token's own candidate, and reading it never consumes the token.
 */
final class ActionTokenImageEndpoint
{
    public const IMAGE_PARAM = 'adct_token_image';

    public function __construct(
        private readonly ActionTokenService $tokens,
        private readonly PosterImages $images,
        private readonly PrivateStorage $storage
    ) {
    }

    /** The image id this request asks for, or 0. */
    public static function requestedAttachmentId(): int
    {
        $raw = $_GET[self::IMAGE_PARAM] ?? null;

        return is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0;
    }

    public function allowedImage(string $token, int $attachmentId): ?PreviewableImage
    {
        $image = $attachmentId < 1 ? null : $this->imageForToken($token);

        return $image?->attachmentId === $attachmentId ? $image : null;
    }

    /**
     * The token's own poster, in exactly the states its preview page shows: a live token, or a used
     * (unexpired) approve/reject token whose approver revisits the page.
     */
    public function imageForToken(string $token): ?PreviewableImage
    {
        try {
            $inspection = $token === '' ? null : $this->tokens->inspect($token);
        } catch (Throwable) {
            return null;
        }
        $binding = $inspection?->binding;
        $viewable = $binding !== null && match ($inspection->status) {
            ActionTokenStatus::VALID => true,
            ActionTokenStatus::USED => in_array($binding->purpose, [ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT], true),
            default => false,
        };

        return $viewable ? $this->images->forBinding($binding) : null;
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
        $image->send($path, 'poster');
    }
}
