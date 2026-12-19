<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Events\ChangeDiff;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use DomainException;
use RuntimeException;

/** Restores the event to the snapshot a change recorded before it; the reversal is itself a trail row. */
final class RevertChangeHandler extends ChangeRemedyHandler
{
    protected const VERB = 'revert';
    protected const ROLE_REFUSAL = 'You are no longer an approver for this parish, so this change cannot be reverted.';
    protected const SUPERSEDED = 'so reverting would discard it. Unpublish or revert the newer change first.';
    protected const DONE = 'The change was reverted and the event restored.';
    protected const NOT_RECOVERED = 'This link did not revert the change.';
    protected const RECOVERED = 'This change had already been reverted.';

    public function purpose(): ActionTokenPurpose
    {
        return ActionTokenPurpose::REVERT_CHANGE;
    }

    protected function alreadyDone(array $row): ?string
    {
        $by = $row['reverted_by'] ?? null;
        if (! is_string($by) || $by === '' || empty($row['reverted_at'])) {
            return null;
        }
        return 'This change has already been reverted by ' . $by . ' at ' . (string) $row['reverted_at'] . ' UTC.';
    }

    protected function page(array $row, ?string $done): ActionTokenPreview
    {
        // The field-level effect, worded as in the notice and the history box. An unreadable side is
        // never diffed: ChangeDiff would report every field as cleared.
        $before = ChangeDiff::decode($row['before_payload'] ?? null);
        $after = ChangeDiff::decode($row['after_payload'] ?? null);
        $diff = ['The recorded before and after values could not be read.'];
        if ($before['ok'] && $after['ok']) {
            $diff = array_map(
                static fn (array $f): string => $f['label'] . ': ' . $f['before'] . ' -> ' . $f['after'],
                ChangeDiff::rows($before['snapshot'], $after['snapshot'])
            );
        }

        return new ActionTokenPreview(
            'Revert this change',
            $done === null
                ? 'Put the event back the way it was before this change. Your button press is what restores it.'
                : 'This change has already been reverted. Nothing further is needed.',
            'Revert the change',
            array_merge(self::baseDetails($row), $diff, $done === null ? [] : [$done]),
            $done === null
        );
    }

    protected function precheck(array $row): void
    {
        if ($this->before($row) === null) {
            throw new DomainException('That change did not record a state to restore.');
        }
    }

    protected function apply(array $row, int $eventId, ActionTokenBinding $binding, string $role, string $now): void
    {
        $before = (array) $this->before($row);
        $replaced = $this->snapshot($eventId); // read first: afterwards both states look the same
        $this->refuseIfEditedSince($row, $replaced);
        $this->savePost($eventId, [
            'post_status' => (string) ($before['status'] ?? 'publish'),
            'post_title' => (string) ($before['title'] ?? ''),
            'post_content' => (string) ($before['content'] ?? ''),
            'post_excerpt' => (string) ($before['excerpt'] ?? ''),
        ], function () use ($eventId, $before): void {
            $assigned = wp_set_object_terms($eventId, array_map('intval', (array) ($before['event_type_term_ids'] ?? [])), EventPostType::TAXONOMY, false);
            if (is_wp_error($assigned) || ! is_array($assigned)) {
                throw new RuntimeException('The event type could not be restored: '
                    . (is_wp_error($assigned) ? $assigned->get_error_message() : 'invalid result'));
            }
            $meta = (array) ($before['meta'] ?? []);
            foreach (self::SNAPSHOT_META as $key) {
                update_post_meta($eventId, $key, $meta[$key] ?? '');
            }
            $thumbnail = (int) ($before['featured_image_id'] ?? 0);
            $thumbnail > 0 ? set_post_thumbnail($eventId, $thumbnail) : delete_post_thumbnail($eventId);
        }, 'The event post could not be restored');

        $changes = $this->table('adct_pi_event_changes');
        if ($this->exec($this->database->prepare(
            "UPDATE {$changes} SET reverted_by = %s, reverted_at = %s, updated_at = %s WHERE id = %d AND reverted_at IS NULL",
            $binding->email,
            $now,
            $now,
            $binding->subjectId
        )) !== 1) {
            throw new DomainException('Someone else has already reverted this change.');
        }
        $this->restoreCandidateStates($eventId, (int) ($row['candidate_id'] ?? 0), (int) ($before['meta']['source_candidate_id'] ?? 0), $now);
        $this->recordChange($eventId, (int) ($row['candidate_id'] ?? 0) ?: null, $binding->email, 'revert', $replaced, $this->snapshot($eventId), $now);
        $this->audit($binding->email, 'change_reverted', $binding->subjectId, ['role' => $role, 'event_id' => $eventId], $now);
    }

    /**
     * wp-admin edits write no trail row, so the trail alone cannot say the event moved on. The event must
     * still be exactly what this change left; otherwise restoring the old snapshot would silently throw the
     * later edit away (the replaced state is kept only in the revert row, which has no undo link).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $current
     */
    private function refuseIfEditedSince(array $row, array $current): void
    {
        $after = ChangeDiff::decode($row['after_payload'] ?? null);
        if (! $after['ok']) {
            throw new DomainException('This change did not record the state it left, so it cannot be checked that the event is unchanged since. Edit the event directly instead.');
        }
        if (self::canonical($after['snapshot']) === self::canonical($current)) {
            return;
        }
        $fields = array_map(static fn (array $f): string => $f['label'], ChangeDiff::rows($after['snapshot'], $current));
        throw new DomainException(
            'The event has been edited since this change' . ($fields === [] ? '' : ' (' . implode(', ', $fields) . ')')
            . ', so reverting would discard those edits. Nothing was reverted. Edit the event directly instead.'
        );
    }

    /**
     * Snapshot normalised for comparison: through JSON (as the trail stored it), keys sorted, event types as a set.
     *
     * @param array<string, mixed> $snapshot
     */
    private static function canonical(array $snapshot): string
    {
        $snapshot = json_decode((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE), true);
        $terms = $snapshot['event_type_term_ids'] ?? [];
        if (is_array($terms)) {
            $terms = array_map('intval', $terms);
            sort($terms);
            $snapshot['event_type_term_ids'] = $terms;
        }
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $value = array_map($sort, $value);
            if (! array_is_list($value)) {
                ksort($value);
            }
            return $value;
        };

        return (string) json_encode($sort($snapshot), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Keep the candidate states consistent with the restored event: the candidate whose change was undone no
     * longer describes the live event, and the one the event is restored to does again. Intake matching accepts a
     * published candidate only while it is the event's source_candidate_id, so exactly one must be published.
     */
    private function restoreCandidateStates(int $eventId, int $revertedCandidateId, int $restoredCandidateId, string $now): void
    {
        $candidates = $this->table('adct_pi_event_candidates');
        if ($revertedCandidateId > 0 && $revertedCandidateId !== $restoredCandidateId) {
            $this->exec($this->database->prepare(
                "UPDATE {$candidates} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND match_event_id = %d",
                'superseded', $now, $revertedCandidateId, 'published', $eventId
            ));
        }
        if ($restoredCandidateId > 0 && $restoredCandidateId !== $revertedCandidateId) {
            $this->exec($this->database->prepare(
                "UPDATE {$candidates} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND match_event_id = %d",
                'published', $now, $restoredCandidateId, 'superseded', $eventId
            ));
        }
    }

    protected function wasRecoveredBy(array $row, ActionTokenBinding $binding): bool
    {
        return ($row['reverted_by'] ?? null) === $binding->email;
    }

    protected function mails(int $eventId, int $changeId): array
    {
        return [
            'Your change was reverted',
            "The change you reverted on event {$eventId} has been undone.",
            'change-reverted:' . $changeId,
            'Your change to an event was undone',
            "A change you made to event {$eventId} on the Archdiocese website has been undone.\n"
                . 'The event now shows the details it had before your change.',
            'change-undone-for-contact:' . $changeId,
        ];
    }

    /** @return array<string, mixed>|null */
    private function before(array $row): ?array
    {
        $raw = $row['before_payload'] ?? null;
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : null;
    }
}
