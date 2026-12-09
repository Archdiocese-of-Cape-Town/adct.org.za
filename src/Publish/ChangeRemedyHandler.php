<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\Infra\Tokens\AtomicActionTokenHandlerInterface;
use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventOccurrenceHooks;
use ADCT\ParishIntake\Publish\Events\Occurrences;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use DateTimeZone;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The two one-click remedies in a change notice (ADR 0008 point 4), acting only on the token POST.
 * The token carries no authority: the presser's live role over the parish is re-read on preview, POST
 * and recovery. Inside one transaction the change row and post are locked, a newer change on the event
 * refuses (before the token is consumed, so the link stays usable), the token is consumed, the remedy
 * applied, the trail and audit written. The presser, and the contact who made the change, are mailed.
 */
abstract class ChangeRemedyHandler implements AtomicActionTokenHandlerInterface
{
    use EventTrail;

    public const SUBJECT_TYPE = 'event_change';

    /** 'revert' or 'unpublish': used in refusals and the audit/cache messages. */
    protected const VERB = '';
    protected const ROLE_REFUSAL = '';
    protected const SUPERSEDED = '';
    protected const DONE = '';
    protected const NOT_RECOVERED = '';
    protected const RECOVERED = '';

    public function __construct(
        protected readonly DatabaseConnectionInterface $database,
        private readonly ApprovalRecipients $recipients,
        private readonly MailerInterface $mailer,
        protected readonly ClockInterface $clock,
        private readonly Occurrences $occurrences,
        private readonly EventListingGeneration $listingGeneration,
        private readonly DateTimeZone $timezone
    ) {
    }

    abstract public function purpose(): ActionTokenPurpose;

    /** Why the remedy has already happened, or null. */
    abstract protected function alreadyDone(array $row): ?string;

    abstract protected function page(array $row, ?string $done): ActionTokenPreview;

    /** Refusals that depend on the row, checked before the token is consumed. */
    protected function precheck(array $row): void
    {
    }

    /** Apply the remedy to the locked event and write its trail and audit rows. */
    abstract protected function apply(array $row, int $eventId, ActionTokenBinding $binding, string $role, string $now): void;

    abstract protected function wasRecoveredBy(array $row, ActionTokenBinding $binding): bool;

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string} presser subject, text, group key; the same for the contact */
    abstract protected function mails(int $eventId, int $changeId): array;

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        $row = $this->change($binding);
        return $row === null || $this->role($row, $binding) === null ? null : $this->page($row, $this->alreadyDone($row));
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        throw new LogicException('A ' . static::VERB . ' requires an atomic token transaction.');
    }

    public function performAtomic(ActionTokenBinding $binding, string $token, ActionTokenService $tokens, string $reason): ActionTokenOutcome
    {
        if ($this->isForeign($binding) || $reason !== '') {
            throw new DomainException('This ' . static::VERB . ' action is unavailable.');
        }

        $this->exec('START TRANSACTION');
        try {
            $row = $this->change($binding, true);
            if ($row === null) {
                throw new DomainException('That change is no longer available.');
            }
            $role = $this->role($row, $binding);
            if ($role === null) {
                throw new DomainException(static::ROLE_REFUSAL);
            }
            $done = $this->alreadyDone($row);
            if ($done !== null) {
                throw new DomainException($done);
            }
            $this->precheck($row);
            $eventId = (int) ($row['event_id'] ?? 0);
            if ($eventId < 1 || ! $this->lockEvent($eventId)) {
                throw new DomainException('The event that was changed no longer exists.');
            }
            // The trail is the authority: any later row on this event means the notice is stale.
            $newer = (int) ($this->row($this->database->prepare(
                'SELECT id FROM ' . $this->table('adct_pi_event_changes') . ' WHERE event_id = %d AND id > %d ORDER BY id ASC LIMIT 1',
                $eventId,
                (int) ($row['id'] ?? 0)
            ))['id'] ?? 0);
            if ($newer > 0) {
                throw new DomainException('A newer change (change ' . $newer . ') has been published on this event since this one, ' . static::SUPERSEDED);
            }
            if ($tokens->consume($token, $binding)->status !== ActionTokenStatus::CONSUMED) {
                throw new DomainException('The ' . static::VERB . ' link was already used or expired.');
            }
            $this->apply($row, $eventId, $binding, $role, $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            $this->exec('COMMIT');
        } catch (Throwable $failure) {
            try {
                $this->exec('ROLLBACK');
            } catch (Throwable $rollbackFailure) {
                throw new RuntimeException(
                    'The ' . static::VERB . ' failed and its transaction could not be rolled back: ' . $rollbackFailure->getMessage(),
                    0,
                    $failure
                );
            }
            throw $failure;
        }

        try {
            clean_post_cache($eventId);
            $this->listingGeneration->bump();
        } catch (Throwable $failure) {
            throw new RuntimeException(
                'Event ' . $eventId . ' was changed by a ' . static::VERB . ', but its listing cache could not be refreshed. '
                . 'Retry from the event history.',
                0,
                $failure
            );
        }
        $this->tell($eventId, $binding, $row);

        $url = get_permalink($eventId);
        return new ActionTokenOutcome(static::DONE, is_string($url) && $url !== '' ? [$url] : []);
    }

    /** A spent link re-opened by its own recipient only reports what happened. */
    public function recover(ActionTokenBinding $binding): ActionTokenOutcome
    {
        $row = $this->change($binding);
        if ($row === null || $this->role($row, $binding) === null || ! $this->wasRecoveredBy($row, $binding)) {
            throw new DomainException(static::NOT_RECOVERED);
        }
        return new ActionTokenOutcome(static::RECOVERED);
    }

    /** Save the event post with occurrence hooks stood down, then rebuild its occurrences once. */
    protected function savePost(int $eventId, array $postData, callable $more, string $failure): void
    {
        $post = get_post($eventId);
        if (! $post instanceof \WP_Post || $post->post_type !== EventPostType::POST_TYPE) {
            throw new DomainException('The event that was changed no longer exists.');
        }
        EventOccurrenceHooks::setPublishingCandidate(true);
        try {
            $saved = wp_insert_post(['ID' => $eventId, 'post_type' => EventPostType::POST_TYPE] + $postData, true);
            if (is_wp_error($saved) || ! is_int($saved) || $saved !== $eventId) {
                throw new RuntimeException($failure . ': ' . (is_wp_error($saved) ? $saved->get_error_message() : 'the post was not updated'));
            }
            $more();
        } finally {
            EventOccurrenceHooks::setPublishingCandidate(false);
        }
        // The ICS feed is built from occurrence rows, so they follow the post.
        $this->occurrences->rebuildEvent($eventId, OccurrenceWindow::rollingTwelveMonths($this->clock->now(), $this->timezone));
    }

    protected function audit(string $actor, string $action, int $subjectId, array $details, string $now): void
    {
        $this->exec($this->database->prepare(
            'INSERT INTO ' . $this->table('adct_pi_audit_log')
            . ' (actor,action,subject_type,subject_id,details,created_at,updated_at) VALUES (%s,%s,%s,%d,%s,%s,%s)',
            $actor,
            $action,
            self::SUBJECT_TYPE,
            $subjectId,
            json_encode($details, JSON_THROW_ON_ERROR),
            $now,
            $now
        ));
    }

    /** The presser, then the contact who made the change unless that is the same address (ADR 0011 cap). */
    private function tell(int $eventId, ActionTokenBinding $binding, array $row): void
    {
        [$subject, $text, $key, $contactSubject, $contactText, $contactKey] = $this->mails($eventId, $binding->subjectId);
        $paragraphs = static fn (string $text): string => '<p>' . str_replace("\n", ' ', $text) . '</p>';
        $this->mailer->enqueue(new OutboundEmail($binding->email, $subject, $paragraphs($text), $text, MailPriority::APPROVER_OR_CHANGE, $key));

        $actor = is_string($row['actor'] ?? null) ? trim($row['actor']) : '';
        if ($actor !== '' && strcasecmp($actor, $binding->email) !== 0) {
            $this->mailer->enqueue(new OutboundEmail($actor, $contactSubject, $paragraphs($contactText), $contactText, MailPriority::APPROVER_OR_CHANGE, $contactKey));
        }
    }

    /** The live role over the change's parish, or null. */
    private function role(array $row, ActionTokenBinding $binding): ?string
    {
        return $this->recipients->roleFor((int) ($row['parish_id'] ?? 0) ?: null, $binding->email);
    }

    private function isForeign(ActionTokenBinding $binding): bool
    {
        return $binding->purpose !== $this->purpose() || $binding->subjectType !== self::SUBJECT_TYPE;
    }

    /** @return array<string, mixed>|null */
    private function change(ActionTokenBinding $binding, bool $lock = false): ?array
    {
        if ($this->isForeign($binding)) {
            return null;
        }
        return $this->row($this->database->prepare(
            'SELECT c.*, parish_meta.meta_value AS parish_id'
            . ' FROM ' . $this->table('adct_pi_event_changes') . ' c'
            . ' LEFT JOIN ' . $this->table('postmeta') . ' parish_meta ON parish_meta.post_id = c.event_id'
            . " AND parish_meta.meta_key = 'parish_id'"
            . ' WHERE c.id = %d' . ($lock ? ' FOR UPDATE' : ''),
            $binding->subjectId
        ));
    }

    /** @return list<string> */
    protected static function baseDetails(array $row): array
    {
        return [
            'Event: ' . (string) ($row['event_id'] ?? '0'),
            'Change: ' . (string) ($row['kind'] ?? 'update'),
            'Recorded by: ' . (string) ($row['actor'] ?? 'Unknown') . ' on ' . (string) ($row['created_at'] ?? '') . ' UTC',
        ];
    }
}
