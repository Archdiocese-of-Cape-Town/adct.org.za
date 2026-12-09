<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;

/**
 * Takes the event off the events page and feed when it was never ours to publish. The post moves to its
 * own status (not trash, which anyone may empty, nor draft); an `unpublish` trail row keeps what was live.
 */
final class UnpublishEventHandler extends ChangeRemedyHandler
{
    public const UNPUBLISHED_STATUS = 'adct_unpublished';

    protected const VERB = 'unpublish';
    protected const ROLE_REFUSAL = 'You are no longer an approver for this parish, so this event cannot be unpublished.';
    protected const SUPERSEDED = 'so unpublishing would remove the newer change instead. Unpublish from the newer change instead.';
    protected const DONE = 'The event was taken off the events page and its calendar feed.';
    protected const NOT_RECOVERED = 'This link did not unpublish the event.';
    protected const RECOVERED = 'This event had already been taken off the events page.';

    public function purpose(): ActionTokenPurpose
    {
        return ActionTokenPurpose::UNPUBLISH_EVENT;
    }

    /** The post's status is the guard: an unpublish may follow a revert and vice versa. */
    protected function alreadyDone(array $row): ?string
    {
        $eventId = (int) ($row['event_id'] ?? 0);
        $post = $eventId > 0 ? get_post($eventId) : null;
        return $post instanceof \WP_Post && $post->post_status === self::UNPUBLISHED_STATUS
            ? 'This event is already off the events page. Nothing further is needed.'
            : null;
    }

    protected function page(array $row, ?string $done): ActionTokenPreview
    {
        return new ActionTokenPreview(
            'Take this event off the events page',
            $done === null
                ? 'The event stops appearing on the events page and in the calendar feed, at once. It is not deleted, '
                    . 'and re-publishing it is a fresh decision by an approver -- this link does not put it back.'
                : 'This event is already off the events page. Nothing further is needed.',
            'Take the event off the events page',
            array_merge(self::baseDetails($row), $done === null ? [] : [$done]),
            $done === null
        );
    }

    protected function apply(array $row, int $eventId, ActionTokenBinding $binding, string $role, string $now): void
    {
        $removed = $this->snapshot($eventId);
        $this->savePost($eventId, ['post_status' => self::UNPUBLISHED_STATUS], static function (): void {
        }, 'The event could not be unpublished');

        $this->exec($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_event_changes') . ' SET updated_at = %s WHERE id = %d',
            $now,
            $binding->subjectId
        ));
        $this->recordChange($eventId, (int) ($row['candidate_id'] ?? 0) ?: null, $binding->email, 'unpublish', $removed, ['status' => self::UNPUBLISHED_STATUS], $now);
        $this->audit($binding->email, 'event_unpublished', $eventId, ['role' => $role, 'event_id' => $eventId, 'change_id' => $binding->subjectId], $now);
    }

    protected function wasRecoveredBy(array $row, ActionTokenBinding $binding): bool
    {
        return $this->alreadyDone($row) !== null;
    }

    protected function mails(int $eventId, int $changeId): array
    {
        return [
            'Your unpublish took effect',
            'The event you took off the events page is no longer listed.',
            'event-unpublished:' . $eventId . ':' . $changeId,
            'An event you asked for is no longer listed',
            "An event you asked to have changed on the Archdiocese website has been taken off the events page and its calendar feed.\n"
                . 'It is not deleted, and an archdiocesan reviewer can put it back.',
            'event-unpublished-for-contact:' . $eventId . ':' . $changeId,
        ];
    }
}
