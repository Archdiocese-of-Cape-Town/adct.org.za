<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventOccurrenceHooks;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use ADCT\ParishIntake\Publish\Events\Occurrences;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Writes one publication in a single transaction: the adct_event post, its meta and type, occurrences,
 * the change-trail row for an update, the candidate states and the audit row. Re-publishing a candidate
 * that is already live on its event is a no-op (idempotent retry). It never copies source material.
 * A change to a live event is prepared twice: once for its target, then again with the locked live snapshot so
 * only the stated fields are overlaid (NoticeOverlay). Post text is sanitised here (PublicationContent).
 * Not final: unit tests subclass it with fakes.
 */
class PublicationStore
{
    use EventTrail;

    public function __construct(
        private DatabaseConnection $database,
        private EventCandidateRepository $candidates,
        private Occurrences $occurrences,
        private EventListingGeneration $listingGeneration,
        private ClockInterface $clock,
        private DateTimeZone $timezone,
        private ?AuditLogRepository $audit = null
    ) {
    }

    public function publish(int $candidateId, callable $prepare): int
    {
        $this->exec('START TRANSACTION');
        $eventId = null;
        $committed = false;

        try {
            $candidates = $this->table('adct_pi_event_candidates');
            $row = $this->row($this->database->prepare("SELECT * FROM {$candidates} WHERE id = %d FOR UPDATE", $candidateId));
            if ($row === null) {
                throw new DomainException('The candidate does not exist.');
            }

            $publication = $prepare($row);
            if (! $publication instanceof Publication || $publication->candidateId !== $candidateId) {
                throw new RuntimeException('The publication policy returned a different candidate.');
            }
            $eventId = $publication->eventId;
            if ($eventId !== null) {
                if (! $this->lockEvent($eventId)) {
                    throw new DomainException('The matched event no longer exists.');
                }
                clean_post_cache($eventId);
            }

            if ($row['status'] === 'published') {
                if ($eventId !== null && (int) get_post_meta($eventId, 'source_candidate_id', true) === $candidateId) {
                    $this->exec('COMMIT');
                    $committed = true;
                    return $this->afterCommit($eventId);
                }
                throw new DomainException('The candidate was already published to another event.');
            }

            $before = null;
            $previousCandidateId = null;
            if ($eventId !== null) {
                $post = get_post($eventId);
                if (! $post instanceof \WP_Post || $post->post_type !== EventPostType::POST_TYPE || $post->post_status !== 'publish') {
                    throw new DomainException('The matched event is not a published adct_event.');
                }
                $before = $this->snapshot($eventId);
                $previousCandidateId = (int) ($before['meta']['source_candidate_id'] ?? 0);
                if ($previousCandidateId > $candidateId) {
                    throw new DomainException('A newer candidate has already updated this event.');
                }
                // A change to a live event starts from the live values (read under the lock) and overlays only
                // what the notice stated, so it cannot erase the venue, contact or description.
                $publication = $prepare($row, $before);
                if (! $publication instanceof Publication || $publication->candidateId !== $candidateId || $publication->eventId !== $eventId) {
                    throw new RuntimeException('The publication policy returned a different candidate.');
                }
            }

            EventOccurrenceHooks::setPublishingCandidate(true);
            try {
                $eventId = $this->writePost($publication, $eventId, $row, $before);
                $this->occurrences->rebuildEvent(
                    $eventId,
                    OccurrenceWindow::rollingTwelveMonths($this->clock->now(), $this->timezone),
                    false
                );
            } finally {
                EventOccurrenceHooks::setPublishingCandidate(false);
            }

            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            if ($before !== null) {
                $kind = match ($publication->kind) {
                    'cancellation' => 'cancel',
                    'postponement' => 'postpone',
                    default => 'update',
                };
                $this->recordChange($eventId, $candidateId, $publication->actor, $kind, $before, $this->snapshot($eventId), $now);
            }

            if ($this->candidates->update($candidateId, ['status' => 'published', 'match_event_id' => $eventId, 'updated_at' => $now]) !== 1) {
                throw new RuntimeException('The candidate publication state could not be saved.');
            }

            // Inside the transaction: a published event missing from the audit trail cannot be filled in later.
            $this->audit?->write($publication->actor, AuditAction::EVENT_PUBLISHED, AuditSubjectType::EVENT, $eventId, [
                'candidate_id' => $candidateId,
                'kind' => $publication->kind,
                'superseded_candidate_id' => $previousCandidateId,
            ]);

            if ($previousCandidateId > 0 && $previousCandidateId !== $candidateId) {
                $this->exec($this->database->prepare(
                    "UPDATE {$candidates} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND match_event_id = %d",
                    'superseded', $now, $previousCandidateId, 'published', $eventId
                ));
            }
            $this->exec('COMMIT');
            $committed = true;
            return $this->afterCommit($eventId);
        } catch (Throwable $failure) {
            if ($committed) {
                throw new RuntimeException(
                    'Event ' . $eventId . ' was committed, but its listing cache could not be refreshed. '
                    . 'Retry publishing candidate ' . $candidateId . ' to repair the cache generation.',
                    0,
                    $failure
                );
            }
            try {
                $this->exec('ROLLBACK');
            } catch (Throwable $rollbackFailure) {
                throw new RuntimeException(
                    'Publication failed and its transaction could not be rolled back: ' . $rollbackFailure->getMessage(),
                    0,
                    $failure
                );
            } finally {
                if ($eventId !== null) {
                    clean_post_cache($eventId);
                }
            }
            throw $failure;
        }
    }

    /** @param array<string, mixed>|null $before */
    private function writePost(Publication $publication, ?int $eventId, array $row, ?array $before): int
    {
        $postData = [
            'post_type' => EventPostType::POST_TYPE,
            'post_status' => 'publish',
            'post_title' => PublicationContent::title($publication->title, $before['title'] ?? null),
            'post_content' => PublicationContent::forPost($publication->description, $before['content'] ?? null),
        ];
        if ($eventId !== null) {
            $postData['ID'] = $eventId;
        }
        $saved = wp_insert_post($postData, true);
        if (is_wp_error($saved) || ! is_int($saved) || $saved < 1) {
            throw new RuntimeException('The event post could not be saved: '
                . (is_wp_error($saved) ? $saved->get_error_message() : 'invalid post ID'));
        }
        $eventId = $saved;

        // A keyword-guessed type never overwrites a type the event already has.
        $fields = json_decode((string) ($row['fields'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $automaticType = is_array($fields) && ($fields['event_type_source'] ?? null) === 'keyword';
        if ($publication->eventType !== null && (! $automaticType || ($before['event_type_term_ids'] ?? []) === [])) {
            $term = get_term_by('slug', $publication->eventType, EventPostType::TAXONOMY);
            if (! $term instanceof \WP_Term) {
                $term = get_term_by('name', $publication->eventType, EventPostType::TAXONOMY);
            }
            if (! $term instanceof \WP_Term) {
                throw new DomainException('The candidate event type does not exist.');
            }
            $assigned = wp_set_object_terms($eventId, [$term->term_id], EventPostType::TAXONOMY);
            if (is_wp_error($assigned) || ! is_array($assigned)) {
                throw new RuntimeException('The event type could not be assigned'
                    . (is_wp_error($assigned) ? ': ' . $assigned->get_error_message() : '.'));
            }
        }

        $details = $publication->details;
        // An editor's featured override survives a later candidate.
        $keepFeatured = $before !== null && get_post_meta($eventId, EventEditor::FEATURED_OVERRIDE_META, true) === '1';
        $meta = [
            'parish_id' => $details->parishId ?? 0,
            'venue_id' => $details->venueId ?? 0,
            'start_local' => $details->startLocal,
            'end_local' => $details->endLocal ?? '',
            'all_day' => $details->allDay,
            'rrule' => $details->rrule ?? '',
            'exdates' => $details->exdates,
            'rdates' => $details->rdates,
            'featured' => $keepFeatured ? in_array($before['meta']['featured'], [true, 1, '1'], true) : $details->featured,
            'status_flag' => $details->statusFlag,
            'source_candidate_id' => $publication->candidateId,
            'contact' => $details->contact,
        ];
        foreach ($meta as $key => $value) {
            update_post_meta($eventId, $key, $value);
            if (get_post_meta($eventId, $key, true) != $value) {
                throw new RuntimeException('The event ' . $key . ' metadata could not be saved.');
            }
        }
        return $eventId;
    }

    private function afterCommit(int $eventId): int
    {
        clean_post_cache($eventId);
        $this->listingGeneration->bump();
        return $eventId;
    }
}
