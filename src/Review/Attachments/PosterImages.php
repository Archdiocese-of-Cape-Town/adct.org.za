<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Attachments;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use Throwable;

/**
 * The stored images a browser may be shown (ADR 0018). A row only becomes a PreviewableImage when it passes
 * every check; anything else is null. Not final: tests replace it with small in-memory fakes.
 */
class PosterImages
{
    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly EventCandidateRepository $candidates
    ) {
    }

    public function findById(int $attachmentId): ?PreviewableImage
    {
        try {
            $row = $attachmentId < 1 ? null : $this->attachments->findStoredById($attachmentId);
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : PreviewableImage::fromRow($row);
    }

    /** @return list<PreviewableImage> The message's browser-readable images, oldest first. */
    public function forMessage(int $messageId): array
    {
        try {
            $rows = $messageId < 1 ? [] : $this->attachments->findStoredImagesForMessage($messageId);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(array_map(PreviewableImage::fromRow(...), $rows)));
    }

    /** @return list<PreviewableImage> The candidate's poster images: from its email, or uploaded with it on My events. */
    public function forCandidate(int $candidateId): array
    {
        if ($candidateId < 1) {
            return [];
        }
        try {
            $messageId = $this->sourceMessageIdForCandidate($candidateId);
            if ($messageId !== null) {
                return $this->forMessage($messageId);
            }
            $rows = $this->attachments->findUploadedForCandidate($candidateId);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(array_map(PreviewableImage::fromRow(...), $rows)));
    }

    /** The message a candidate was parsed from; null for manual and portal entries. */
    public function sourceMessageIdForCandidate(int $candidateId): ?int
    {
        $messageId = $candidateId < 1 ? 0 : (int) ($this->candidates->findById($candidateId)['message_id'] ?? 0);

        return $messageId > 0 ? $messageId : null;
    }

    /**
     * The poster behind an emailed token page. The pages are public, so the token is the only authorisation;
     * resolving strictly through the token's own candidate stops the image URL enumerating the private store.
     */
    public function forBinding(ActionTokenBinding $binding): ?PreviewableImage
    {
        return $binding->subjectType === 'event_candidate' ? ($this->forCandidate($binding->subjectId)[0] ?? null) : null;
    }
}
