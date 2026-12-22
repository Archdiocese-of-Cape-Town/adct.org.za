<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResults;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\Infra\Tokens\AtomicActionTokenHandlerInterface;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeZone;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The submitter's Confirm or Deny link (ADR 0004, 0008). Confirm moves each draft to awaiting_approval;
 * when the submitter is themselves an active approver for the parish (a reviewer, or the deanery's
 * approver), the confirmation is also the approval (`approved_via = self`) and the event publishes.
 * Deny rejects. Either acts only on POST, once, inside one transaction that consumes the token.
 * ADR 0033: the same links answer "found on X, publish?" for a web feed item; yes is the parish's
 * confirmation and never an approval.
 */
final class ConfirmationDecisionHandler implements AtomicActionTokenHandlerInterface
{
    private const PREVIEW_FIELDS = [
        'title' => 'Event',
        'event_date' => 'Date',
        'event_time' => 'Time',
        'venue' => 'Venue',
        'description' => 'Description',
    ];
    private const PUBLISHED = 'Thank you. Your event has been approved and published.';
    private const CHANGED = 'Thank you. Your change is now on the events page.';
    private const REST_WAITS = ' The rest will be checked by your dean or the archdiocese shortly.';

    public function __construct(
        private readonly ActionTokenPurpose $action,
        private readonly DatabaseConnection $database,
        private readonly ApprovalRouteResolver $routes,
        private readonly CandidatePublisher $publisher,
        private readonly ClockInterface $clock,
        private readonly ReviewQueuePolicy $policy = new ReviewQueuePolicy(),
        private readonly ?PublicationAuthorityInterface $authority = null
    ) {
        if (! in_array($action, [ActionTokenPurpose::CONFIRM, ActionTokenPurpose::DENY], true)) {
            throw new LogicException('Only confirmation and denial can use this handler.');
        }
    }

    public function purpose(): ActionTokenPurpose
    {
        return $this->action;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        $rows = $this->supports($binding) ? $this->candidates($binding) : [];
        if ($binding->subjectType === 'inbound_message') {
            $rows = $this->drafts($rows);
        }
        if ($rows === []) {
            return null;
        }
        $details = [];
        foreach ($rows as $row) {
            $fields = json_decode((string) ($row['fields'] ?? ''), true, 32);
            $parts = [];
            $ai = is_array($fields) ? AiFilledFields::of($fields) : [];
            foreach (is_array($fields) ? self::PREVIEW_FIELDS : [] as $key => $label) {
                if (is_string($fields[$key] ?? null) && trim($fields[$key]) !== '') {
                    $parts[] = $label . (in_array($key, $ai, true) ? ' (filled in by AI, please check)' : '') . ': ' . $this->truncate($fields[$key]);
                }
            }
            $details[] = $parts === [] ? 'Event details unavailable' : implode(' | ', $parts);
        }
        $deny = $this->action === ActionTokenPurpose::DENY;
        if ((int) ($rows[0]['message_id'] ?? 0) < 1 && ($rows[0]['source'] ?? '') === SourceType::RSS) {
            return new ActionTokenPreview(
                $deny ? 'Do not publish this event' : 'Publish this event?',
                $deny
                    ? 'We found this event on your parish\'s website. Saying no means it is not published.'
                    : 'We found this event on your parish\'s website. Saying yes sends it to your dean or the archdiocese for approval.',
                $deny ? 'No, do not publish' : 'Yes, publish',
                $details
            );
        }

        return new ActionTokenPreview(
            $deny ? 'Deny event' : 'Confirm event preview',
            $deny
                ? 'Please check the event below. Denial will reject it.'
                : 'Please check the event below. Confirmation sends it to an approver. If you are a verified contact changing a published event, or an approver yourself, it can go live straight away.',
            $deny ? 'Deny event' : 'Confirm preview',
            $details
        );
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        throw new LogicException('A confirmation decision requires an atomic token transaction.');
    }

    /** Publishes a self-approval whose transaction committed but whose publishing did not finish. */
    public function recover(ActionTokenBinding $binding): ActionTokenOutcome
    {
        if ($this->action !== ActionTokenPurpose::CONFIRM || ! $this->supports($binding)) {
            throw new DomainException('There is no self-approval to complete.');
        }
        $pending = array_filter($this->candidates($binding), static fn (array $row): bool => in_array($row['approved_via'] ?? null, ['self', 'contact_change'], true)
            && ($row['approved_by'] ?? null) === $binding->email
            && ($row['confirmed_by'] ?? null) === $binding->email
            && ($row['status'] ?? null) === 'awaiting_approval');
        if ($pending === []) {
            throw new DomainException('This confirmation has already been completed.');
        }

        $changesOnly = array_filter($pending, static fn (array $row): bool => $row['approved_via'] !== 'contact_change') === [];

        return new ActionTokenOutcome(
            $changesOnly ? self::CHANGED : self::PUBLISHED,
            $this->publish(array_map(static fn (array $row): int => (int) $row['id'], $pending))
        );
    }

    public function performAtomic(ActionTokenBinding $binding, string $token, ActionTokenService $tokens, string $reason): ActionTokenOutcome
    {
        $deny = $this->action === ActionTokenPurpose::DENY;
        if (! $this->supports($binding) || (! $deny && $reason !== '')) {
            throw new DomainException('The confirmation action is not available.');
        }
        $this->execute('START TRANSACTION');
        $selfApproved = [];
        $changesOnly = true;
        try {
            $rows = $this->candidates($binding, true);
            if ($rows === []) {
                throw new DomainException('No undecided candidates remain.');
            }
            $drafts = $this->drafts($rows);
            if ($drafts === [] || ($binding->subjectType === 'event_candidate' && count($drafts) !== 1)) {
                throw new DomainException('An event was already decided.');
            }
            $facts = array_map(fn (array $row): array => $this->facts($row, $binding), $drafts);
            if ($tokens->consume($token, $binding)->status !== ActionTokenStatus::CONSUMED) {
                throw new DomainException('The confirmation link has already been used or has expired.');
            }
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            [$table, $audit] = [$this->table('adct_pi_event_candidates'), $this->table('adct_pi_audit_log')];
            foreach ($drafts as $index => $row) {
                $id = (int) $row['id'];
                ['unknown_sender' => $unknown, 'dmarc_fail' => $dmarc, 'self' => $self, 'contact' => $contact] = $facts[$index];
                // ADR 0036: a verified contact's confirmed change to a published event is approved by that
                // authority; the publisher asks it again, live, before anything goes out.
                $via = $self ? 'self' : ($contact ? 'contact_change' : null);
                if ($deny) {
                    $query = $this->database->prepare(
                        "UPDATE {$table} SET status = %s, decided_by = %s, decided_at = %s, decision_note = %s, updated_at = %s"
                        . ' WHERE id = %d AND status = %s',
                        'rejected', $binding->email, $now, $reason, $now, $id, 'draft'
                    );
                } else {
                    $notes = json_decode((string) ($row['notes'] ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
                    if (! is_array($notes) || ! array_is_list($notes)) {
                        throw new RuntimeException('Candidate review notes are invalid.');
                    }
                    foreach (['unknown_sender' => $unknown, 'dmarc_fail' => $dmarc] as $flag => $set) {
                        if ($set && ! in_array($flag, $notes, true)) {
                            $notes[] = $flag;
                        }
                    }
                    $approval = $via !== null ? '%s' : 'NULL';
                    $query = $this->database->prepare(
                        "UPDATE {$table} SET status = %s, confirmed_by = %s, confirmed_at = %s, approved_by = {$approval},"
                        . " approved_at = {$approval}, approved_via = {$approval}, notes = %s, updated_at = %s WHERE id = %d AND status = %s",
                        'awaiting_approval', $binding->email, $now,
                        ...[...($via !== null ? [$binding->email, $now, $via] : []), json_encode($notes, JSON_THROW_ON_ERROR), $now, $id, 'draft']
                    );
                }
                if ($this->execute($query) !== 1) {
                    throw new RuntimeException('The candidate decision was not saved.');
                }
                $this->execute($this->database->prepare(
                    "INSERT INTO {$audit} (actor, action, subject_type, subject_id, details, created_at, updated_at)"
                    . ' VALUES (%s, %s, %s, %d, %s, %s, %s)',
                    $binding->email,
                    ($deny ? AuditAction::SUBMITTER_DENIED : AuditAction::SUBMITTER_CONFIRMED)->value,
                    'event_candidate',
                    $id,
                    json_encode([
                        'approved_via' => $via,
                        'unknown_sender' => $unknown,
                        'dmarc_fail' => $dmarc,
                        'reason' => $deny ? $reason : null,
                    ], JSON_THROW_ON_ERROR),
                    $now,
                    $now
                ));
                if ($via !== null) {
                    $selfApproved[] = $id;
                    $changesOnly = $changesOnly && $via === 'contact_change';
                }
            }
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            try {
                $this->execute('ROLLBACK');
            } catch (Throwable) {
                throw new RuntimeException('A confirmation decision failed and rollback failed.', 0, $failure);
            }
            throw $failure;
        }
        $urls = $this->publish($selfApproved);

        return match (true) {
            $deny => new ActionTokenOutcome('Your decision has been recorded. Thank you.'),
            $selfApproved !== [] => new ActionTokenOutcome(
                ($changesOnly ? self::CHANGED : self::PUBLISHED) . (count($selfApproved) < count($drafts) ? self::REST_WAITS : ''),
                $urls
            ),
            default => new ActionTokenOutcome('Thank you, your dean or the archdiocese will approve it shortly.'),
        };
    }

    private function supports(ActionTokenBinding $binding): bool
    {
        return $binding->purpose === $this->action
            && ($binding->subjectType === 'event_candidate'
                || ($this->action === ActionTokenPurpose::CONFIRM && $binding->subjectType === 'inbound_message'));
    }

    /**
     * Refuses a draft whose preview was never deliverably queued to this recipient, then reports its
     * review flags and whether this confirmation also approves it.
     *
     * @param array<string, mixed> $row
     * @return array{unknown_sender: bool, dmarc_fail: bool, self: bool, contact: bool}
     */
    private function facts(array $row, ActionTokenBinding $binding): array
    {
        $messageId = (int) ($row['message_id'] ?? 0);
        if ($messageId < 1) {
            return $this->foundFacts($row, $binding);
        }
        $message = $this->row($this->database->prepare(
            'SELECT confirmation_status, sender_email, auth_results FROM ' . $this->table('adct_pi_inbound_messages') . ' WHERE id = %d',
            $messageId
        ));
        // The original preview, plus any reminder or fresh preview after a reply with changes (ADR 0029).
        $mails = $this->rows($this->database->prepare(
            'SELECT status, recipient, group_key FROM ' . $this->table('adct_pi_mail_queue')
            . ' WHERE group_key = %s OR group_key LIKE %s OR group_key LIKE %s ORDER BY id ASC LIMIT 20',
            'confirmation:' . $messageId,
            'confirmation-reply:' . $messageId . ':%',
            'confirmation-reminder:' . $messageId . ':%'
        ));
        $deliverable = static fn (array $mail): bool => in_array($mail['status'] ?? null, ['queued', 'sending', 'sent'], true);
        $original = array_values(array_filter($mails, static fn (array $mail): bool => ($mail['group_key'] ?? null) === 'confirmation:' . $messageId));
        $toRecipient = array_filter($mails, static fn (array $mail): bool => $deliverable($mail)
            && strcasecmp((string) ($mail['recipient'] ?? ''), $binding->email) === 0);
        // #176: a reviewer's Resend is a fresh preview of this one candidate. When it is deliverably queued to
        // the link's own address it stands in for the original, which is usually why it was resent.
        $resent = $this->deliverableResend((int) ($row['id'] ?? 0), $binding->email, $deliverable);
        $originalDelivered = in_array($message['confirmation_status'] ?? null, ['queued', 'sent'], true)
            && count($original) === 1
            && $deliverable($original[0]);
        if (
            ! ($originalDelivered || $resent)
            || ($toRecipient === [] && ! $resent)
            || ! in_array($row['match_kind'] ?? null, ['new', 'update', 'cancellation', 'postponement'], true)
        ) {
            throw new DomainException('This event does not have a deliverable confirmation preview.');
        }
        $fields = json_decode((string) ($row['fields'] ?? ''), true, 32);
        $parishId = (int) ($row['parish_id'] ?? 0);
        if (! is_array($fields) || (isset($fields['parish_id']) && (int) $fields['parish_id'] !== $parishId)) {
            throw new DomainException('The parish in the preview does not match the candidate.');
        }
        $sender = (string) ($message['sender_email'] ?? '');
        $auth = $message['auth_results'] ?? null;
        $dmarc = is_string($auth) && $auth !== '' && AuthenticationResults::fromJson($auth)->hasReportedDmarcFailure();
        $verified = $this->row($this->database->prepare(
            'SELECT id FROM ' . $this->table('adct_pi_parish_contacts') . ' WHERE email = %s AND parish_id = %d AND trust = %s LIMIT 1',
            strtolower(trim($sender)),
            $parishId,
            'verified'
        )) !== null;

        return [
            'unknown_sender' => ! $verified,
            'dmarc_fail' => $dmarc,
            // Self-approval is only for a new event, from the original sender, with nothing left to review.
            // (`contact` below is the change-to-a-published-event route for a verified contact.)
            'self' => $this->action === ActionTokenPurpose::CONFIRM
                && ! $dmarc
                && ($row['match_kind'] ?? null) === 'new'
                && empty($fields['match_review_required'])
                && strcasecmp($sender, $binding->email) === 0
                && $this->readyToPublish($row, $fields)
                && $this->isActiveApprover($parishId, $binding->email),
            'contact' => $this->action === ActionTokenPurpose::CONFIRM
                && ! $dmarc
                && $verified
                && in_array($row['match_kind'] ?? null, ['update', 'cancellation', 'postponement'], true)
                && (int) ($row['match_event_id'] ?? 0) > 0
                && empty($fields['match_review_required'])
                && AiFilledFields::keyFields($fields) === []
                && strcasecmp($sender, $binding->email) === 0
                && $this->readyToPublish($row, $fields)
                && $this->eventBelongsTo((int) $row['match_event_id'], $parishId)
                && $this->authority?->allowsContactChange(
                    ['approved_by' => $binding->email, 'approved_via' => 'contact_change', 'parish_id' => $parishId, 'match_kind' => $row['match_kind'], 'match_event_id' => $row['match_event_id']],
                    new SenderLookupResult(strtolower(trim($sender)), SenderTrust::VERIFIED, [$parishId])
                ) === true,
        ];
    }

    /** The live event may have moved to another parish since the match; then a person decides. */
    private function eventBelongsTo(int $eventId, int $parishId): bool
    {
        $meta = $this->row($this->database->prepare(
            'SELECT meta_value FROM ' . $this->table('postmeta') . ' WHERE post_id = %d AND meta_key = %s LIMIT 1',
            $eventId,
            'parish_id'
        ));

        return (int) ($meta['meta_value'] ?? 0) === $parishId;
    }

    /**
     * Whether a resend of exactly this candidate's confirmation is deliverably queued to this address.
     *
     * @param callable(array<string, mixed>): bool $deliverable
     */
    private function deliverableResend(int $candidateId, string $email, callable $deliverable): bool
    {
        if ($candidateId < 1) {
            return false;
        }
        $prefix = 'confirmation-resend:' . $candidateId . ':';
        foreach ($this->rows($this->database->prepare(
            'SELECT status, recipient, group_key FROM ' . $this->table('adct_pi_mail_queue')
            . ' WHERE group_key LIKE %s AND recipient = %s ORDER BY id DESC LIMIT 20',
            $prefix . '%',
            strtolower($email)
        )) as $mail) {
            if (str_starts_with((string) ($mail['group_key'] ?? ''), $prefix) && $deliverable($mail)
                && strcasecmp((string) ($mail['recipient'] ?? ''), $email) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A self-approval commits before publishing, so it is offered only when the event could publish now: a
     * title and a readable date (the publisher refuses an event without both). Otherwise the confirmation goes
     * to a reviewer like any other, who can edit it or acknowledge the unread date.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     */
    private function readyToPublish(array $row, array $fields): bool
    {
        foreach (['title', 'event_date'] as $key) {
            if (! is_string($fields[$key] ?? null) || trim($fields[$key]) === '') {
                return false;
            }
        }

        return ! $this->policy->hasUnresolvedDate($row);
    }

    /**
     * ADR 0033: a web feed item has no message. It may be answered only by a verified contact of its parish
     * (checked now) to whom a "found on" email for its source was deliverably queued; it never self-approves.
     *
     * @param array<string, mixed> $row
     * @return array{unknown_sender: bool, dmarc_fail: bool, self: bool, contact: bool}
     */
    private function foundFacts(array $row, ActionTokenBinding $binding): array
    {
        [$sourceId, $parishId] = [(int) ($row['source_id'] ?? 0), (int) ($row['parish_id'] ?? 0)];
        if (($row['source'] ?? '') !== SourceType::RSS || $sourceId < 1 || $parishId < 1) {
            throw new DomainException('A confirmation needs its original inbound message.');
        }
        $mails = $this->rows($this->database->prepare(
            'SELECT status, recipient, group_key FROM ' . $this->table('adct_pi_mail_queue')
            . ' WHERE group_key LIKE %s AND recipient = %s ORDER BY id ASC LIMIT 20',
            'found-on:' . $sourceId . ':%',
            strtolower($binding->email)
        ));
        $deliverable = array_filter($mails, static fn (array $mail): bool => in_array($mail['status'] ?? null, ['queued', 'sending', 'sent'], true)
            && strcasecmp((string) ($mail['recipient'] ?? ''), $binding->email) === 0);
        $verified = $this->row($this->database->prepare(
            'SELECT id FROM ' . $this->table('adct_pi_parish_contacts') . ' WHERE email = %s AND parish_id = %d AND trust = %s LIMIT 1',
            strtolower(trim($binding->email)),
            $parishId,
            'verified'
        )) !== null;
        if ($deliverable === [] || ! $verified || ! in_array($row['match_kind'] ?? null, ['new', 'update', 'cancellation', 'postponement'], true)) {
            throw new DomainException('This event does not have a deliverable confirmation preview.');
        }

        return ['unknown_sender' => false, 'dmarc_fail' => false, 'self' => false, 'contact' => false];
    }

    /** Resolved live: an unblocked, active account that reviews everything or approves this parish's deanery. */
    private function isActiveApprover(int $parishId, string $email): bool
    {
        if ($this->row($this->database->prepare(
            'SELECT id FROM ' . $this->table('adct_pi_parish_contacts') . ' WHERE email = %s AND trust = %s LIMIT 1',
            $email,
            'blocked'
        )) !== null) {
            return false;
        }
        $user = get_user_by('email', $email);
        if (! $user instanceof \WP_User || (int) $user->user_status !== 0) {
            return false;
        }
        if (user_can($user, Capabilities::REVIEW)) {
            return true;
        }
        if ($parishId < 1 || ! user_can($user, Capabilities::APPROVE_DEANERY)) {
            return false;
        }
        foreach ($this->routes->forParish($parishId)->approvers as $approver) {
            if ($approver->wpUserId === (int) $user->ID && strcasecmp($approver->email, $email) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $ids
     * @return list<string> the published events' permalinks
     */
    private function publish(array $ids): array
    {
        $urls = [];
        $failure = null;
        foreach ($ids as $id) {
            // One draft that cannot publish must not keep the others of a Confirm-all from publishing.
            try {
                $url = get_permalink($this->publisher->publish($id));
                $urls[] = is_string($url) && $url !== '' ? $url : throw new RuntimeException('The published event permalink is unavailable.');
            } catch (Throwable $error) {
                error_log('[ADCT Parish Intake] Self-approved candidate ' . $id . ' was not published (' . get_class($error) . ').');
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            // The rest are published; replaying the link runs recover() for whatever is left.
            throw $failure;
        }

        return $urls;
    }

    /** @return list<array<string, mixed>> */
    private function candidates(ActionTokenBinding $binding, bool $lock = false): array
    {
        return $this->rows($this->database->prepare(
            'SELECT * FROM ' . $this->table('adct_pi_event_candidates')
            . ' WHERE ' . ($binding->subjectType === 'inbound_message' ? 'message_id' : 'id') . ' = %d ORDER BY id ASC'
            . ($lock ? ' FOR UPDATE' : ''),
            $binding->subjectId
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function drafts(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => ($row['status'] ?? null) === 'draft'));
    }

    private function truncate(string $value): string
    {
        if (strlen($value) <= 1000) {
            return $value;
        }
        $value = substr($value, 0, 1000);
        while ($value !== '' && preg_match('//u', $value) !== 1) {
            $value = substr($value, 0, -1);
        }

        return $value . '…';
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The confirmation decision database read failed.');
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The confirmation decision database read failed.');
        }

        return array_values($rows);
    }

    private function execute(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The confirmation decision database write failed.');
        }

        return $result;
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The confirmation database prefix is invalid.');
        }

        return '`' . $prefix . $suffix . '`';
    }
}
