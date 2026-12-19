<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Attachments;

use ADCT\ParishIntake\Review\Attachments\PosterImages;
use ADCT\ParishIntake\Review\Attachments\PreviewableImage;

/** An in-memory PosterImages; forBinding() is the real one, running over these answers. */
final class KnownPosterImages extends PosterImages
{
    /**
     * @param list<PreviewableImage> $images
     * @param array<int, int> $messageByCandidate
     */
    public function __construct(private array $images = [], private array $messageByCandidate = [])
    {
    }

    public function findById(int $attachmentId): ?PreviewableImage
    {
        foreach ($this->images as $image) {
            if ($image->attachmentId === $attachmentId) {
                return $image;
            }
        }

        return null;
    }

    public function forMessage(int $messageId): array
    {
        return array_values(array_filter($this->images, static fn (PreviewableImage $image): bool => $image->messageId === $messageId));
    }

    public function sourceMessageIdForCandidate(int $candidateId): ?int
    {
        return $this->messageByCandidate[$candidateId] ?? null;
    }
}
