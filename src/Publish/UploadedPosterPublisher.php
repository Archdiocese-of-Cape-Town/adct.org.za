<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use Throwable;

/**
 * ADR 0037, amending ADR 0025: a poster the parish uploaded on My events for one new event goes live when a person
 * approves that event, credited to that approver. An emailed attachment is never offered here; it still needs its
 * own decision. Runs after the publication has committed, once per event, and never fails it.
 */
class UploadedPosterPublisher
{
    /** Set before the copy: a repeated approval link neither copies twice nor puts back a poster staff removed. */
    public const DONE_META = '_adct_pi_uploaded_poster';

    public function __construct(
        private readonly EventCandidateRepository $candidates,
        private readonly AttachmentRepository $attachments,
        private readonly PrivateStorage $storage,
        private readonly AuditLogRepository $audit
    ) {
    }

    public function publish(int $candidateId, int $eventId): void
    {
        try {
            $candidate = $this->candidates->findById($candidateId);
            $approver = trim((string) ($candidate['approved_by'] ?? ''));
            if (($candidate['source'] ?? null) !== 'portal' || ($candidate['match_kind'] ?? null) !== 'new' || $approver === '') {
                return;
            }
            $poster = $this->attachments->findUploadedForCandidate($candidateId)[0] ?? null;
            $posterId = (int) ($poster['id'] ?? 0);
            if ($poster === null || trim((string) ($poster['storage_path'] ?? '')) === ''
                || add_post_meta($eventId, self::DONE_META, $posterId, true) === false) {
                return;
            }
            // The approval can come from an emailed link or the deans' page, where wp-admin's file functions are not loaded.
            if (defined('ABSPATH') && ! function_exists('wp_handle_sideload')) {
                foreach (['file', 'media', 'image'] as $include) {
                    require_once ABSPATH . 'wp-admin/includes/' . $include . '.php';
                }
            }
            $store = new SourceMaterialStore($this->attachments, $this->storage, new ActorResolver(static fn (): string => $approver), $this->audit);
            $store->promote($eventId, $posterId, SourceAttachment::ROLE_POSTER);
        } catch (Throwable $failure) {
            // The event is live; staff can still add the poster on the event screen.
            error_log('[ADCT Parish Intake] The uploaded poster of event ' . $eventId . ' was not published: ' . $failure->getMessage());
        }
    }
}
