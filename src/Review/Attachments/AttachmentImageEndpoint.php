<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Attachments;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use Throwable;

/** Streams one stored image to a logged-in reviewer (ADR 0018); the private directory itself stays deny-all. */
final class AttachmentImageEndpoint
{
    public const ACTION = 'adct_pi_attachment_image';
    public const ID_PARAM = 'attachment_id';

    private const NONCE_PREFIX = 'adct_pi_attachment_image_';

    public function __construct(
        private readonly PosterImages $images,
        private readonly PrivateStorage $storage
    ) {
    }

    public function handleRequest(): void
    {
        if (! current_user_can(Capabilities::REVIEW)) {
            wp_die(esc_html__('You are not allowed to view intake attachments.', 'adct-parish-intake'), '', ['response' => 403]);
        }
        $raw = $_GET[self::ID_PARAM] ?? null;
        $attachmentId = is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0;
        if ($attachmentId < 1) {
            $this->notFound();
        }
        // Bound to the id, so one image link cannot be replayed for another attachment.
        check_admin_referer(self::NONCE_PREFIX . $attachmentId);
        $image = $this->images->findById($attachmentId) ?? $this->notFound();
        try {
            $path = $this->storage->resolveAttachmentPath($image->storageName);
        } catch (Throwable) {
            $this->notFound();
        }
        $image->send($path, 'attachment');
    }

    public function imageUrl(int $attachmentId): string
    {
        return wp_nonce_url(
            add_query_arg(['action' => self::ACTION, self::ID_PARAM => $attachmentId], admin_url('admin-post.php')),
            self::NONCE_PREFIX . $attachmentId
        );
    }

    private function notFound(): never
    {
        wp_die(esc_html__('That attachment is not available for preview.', 'adct-parish-intake'), '', ['response' => 404]);
    }
}
