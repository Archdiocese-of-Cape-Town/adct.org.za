<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\CandidatePublisher;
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
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;

/** An approver's emailed Approve or Reject link (ADR 0008): one conditional UPDATE, so the first to act wins. */
final class ApprovalDecisionHandler implements AtomicActionTokenHandlerInterface
{
    use ApprovalSql;

    public function __construct(
        private readonly ActionTokenPurpose $action,
        private readonly DatabaseConnection $database,
        private readonly ApprovalRecipients $recipients,
        private readonly CandidatePublisher $publisher,
        private readonly MailerInterface $mailer,
        private readonly ClockInterface $clock
    ) {
        if (! in_array($action, [ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT], true)) {
            throw new LogicException('An approval handler needs an approval or rejection purpose.');
        }
    }

    public function purpose(): ActionTokenPurpose
    {
        return $this->action;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        $row = $this->candidate($binding);
        if ($row === null || ! $this->entitled($row, $binding)) {
            return null;
        }
        $fields = json_decode((string) ($row['fields'] ?? ''), true);
        if (! is_array($fields)) {
            throw new RuntimeException('The approval preview is invalid.');
        }
        $parish = (int) ($row['parish_id'] ?? 0) > 0 ? $this->row($this->database->prepare(
            'SELECT name FROM ' . $this->table('adct_pi_parishes') . ' WHERE id = %d',
            (int) $row['parish_id']
        )) : null;
        $details = ApprovalPreview::lines($fields, $parish['name'] ?? null);
        $message = (int) ($row['message_id'] ?? 0) > 0 ? $this->row($this->database->prepare(
            'SELECT sender_email, sender_name FROM ' . $this->table('adct_pi_inbound_messages') . ' WHERE id = %d',
            (int) $row['message_id']
        )) : null;
        if ($message !== null) {
            $details[] = ApprovalPreview::submittedBy($message['sender_email'] ?? null, $message['sender_name'] ?? null);
        } elseif (($row['source'] ?? '') === 'portal') {
            $details[] = 'Submitted on My events by: ' . (string) ($row['confirmed_by'] ?? 'Unknown');
        } elseif (($row['source'] ?? '') === 'rss') {
            // ADR 0033: found on a parish website; the parish's yes is its confirmation.
            $details[] = 'Found on a parish website; ' . (($row['confirmed_by'] ?? null) !== null
                ? 'the parish confirmed it (' . (string) $row['confirmed_by'] . ').' : 'nobody has confirmed it.');
        } elseif (in_array($row['source'] ?? '', ['ics', 'pdf_url'], true)) {
            $details[] = 'From a ' . (($row['source'] ?? '') === 'ics' ? 'calendar' : 'PDF') . ' source; nobody has confirmed it.';
        }
        $notes = ApprovalPreview::notes($row['notes'] ?? null);
        if (in_array('unknown_sender', $notes, true)) {
            $details[] = 'Warning: unknown sender. Check the parish before approving.';
        }
        if (in_array('dmarc_fail', $notes, true)) {
            $details[] = 'Warning: reported DMARC failure. Verify the sender before approving.';
        }
        foreach (ApprovalPreview::unreadable($notes) as $unreadable) {
            $details[] = 'Warning: ' . $unreadable;
        }
        $decided = $this->decision($row);
        return new ActionTokenPreview(
            $decided === null ? 'Review event' : 'Event already decided',
            $decided ?? 'Check this event before making a decision. Only your button press records it.',
            $this->action === ActionTokenPurpose::APPROVE_EVENT ? 'Approve and publish' : 'Reject event',
            $details,
            $decided === null || ($row['status'] === 'awaiting_approval'
                && $row['decided_by'] === $binding->email
                && $this->action === ActionTokenPurpose::APPROVE_EVENT)
        );
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        throw new LogicException('Approver decisions require an atomic token transaction.');
    }

    public function performAtomic(
        ActionTokenBinding $binding,
        string $token,
        ActionTokenService $tokens,
        string $reason
    ): ActionTokenOutcome {
        $approve = $this->action === ActionTokenPurpose::APPROVE_EVENT;
        if ($binding->purpose !== $this->action || $binding->subjectType !== 'event_candidate'
            || ($approve && $reason !== '')) {
            throw new DomainException('This approval action is unavailable.');
        }

        $this->execute('START TRANSACTION');
        try {
            $row = $this->candidate($binding, true);
            if ($row === null || ! $this->entitled($row, $binding)) {
                throw new DomainException('This approver is no longer assigned.');
            }
            if ($this->decision($row) !== null || $row['status'] !== 'awaiting_approval') {
                throw new DomainException($this->decision($row) ?? 'This event is not awaiting approval.');
            }
            $fields = json_decode((string) ($row['fields'] ?? ''), true);
            if (! is_array($fields)
                || ($approve && ($this->needsManualReview($row, $fields) || ($row['match_kind'] ?? null) !== 'new'))) {
                throw new DomainException('A matched or ambiguous event needs manual review.');
            }
            if ($tokens->consume($token, $binding)->status !== ActionTokenStatus::CONSUMED) {
                throw new DomainException('The approval link was already used or expired.');
            }
            $now = $this->utcNow();
            $table = $this->table('adct_pi_event_candidates');
            $role = $this->role($row, $binding);
            $guard = ' WHERE id = %d AND status = %s AND approved_by IS NULL AND decided_at IS NULL';
            $query = $approve
                ? $this->database->prepare(
                    "UPDATE {$table} SET approved_by = %s, approved_at = %s, approved_via = %s,"
                    . ' decided_by = %s, decided_at = %s, updated_at = %s' . $guard,
                    $binding->email, $now, $role, $binding->email, $now, $now, $binding->subjectId, 'awaiting_approval'
                )
                : $this->database->prepare(
                    "UPDATE {$table} SET status = %s, decided_by = %s, decided_at = %s,"
                    . ' decision_note = %s, updated_at = %s' . $guard,
                    'rejected', $binding->email, $now, $reason, $now, $binding->subjectId, 'awaiting_approval'
                );
            if ($this->execute($query) !== 1) {
                throw new DomainException('Someone else has already decided this event.');
            }
            $this->execute($this->database->prepare(
                'INSERT INTO ' . $this->table('adct_pi_audit_log')
                . ' (actor,action,subject_type,subject_id,details,created_at,updated_at) VALUES (%s,%s,%s,%d,%s,%s,%s)',
                $binding->email, $approve ? 'approver_approved' : 'approver_rejected', 'event_candidate',
                $binding->subjectId,
                json_encode(['role' => $role, 'reason' => $approve ? null : $reason], JSON_THROW_ON_ERROR),
                $now, $now
            ));
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->execute('ROLLBACK');
            throw $failure;
        }
        return $this->complete($binding);
    }

    public function recover(ActionTokenBinding $binding): ActionTokenOutcome
    {
        $row = $this->candidate($binding);
        if ($row === null || ! $this->entitled($row, $binding)
            || ($row['decided_by'] ?? null) !== $binding->email
            || ($this->action === ActionTokenPurpose::APPROVE_EVENT
                ? ! in_array($row['status'], ['awaiting_approval', 'published'], true)
                    || ! in_array($row['approved_via'], ['dean', 'reviewer'], true)
                : $row['status'] !== 'rejected')) {
            throw new DomainException('This link did not decide the event.');
        }
        return $this->complete($binding);
    }

    /** Publishes an approval (or mails a rejection) once the decision is committed; recover() re-runs it. */
    private function complete(ActionTokenBinding $binding): ActionTokenOutcome
    {
        $row = $this->candidate($binding);
        if ($row === null) {
            throw new RuntimeException('The decided candidate could not be read.');
        }
        $submitter = is_string($row['confirmed_by'] ?? null) && filter_var($row['confirmed_by'], FILTER_VALIDATE_EMAIL)
            ? strtolower($row['confirmed_by']) : null;
        if ($this->action === ActionTokenPurpose::REJECT_EVENT) {
            if ($submitter !== null) {
                $reason = trim((string) ($row['decision_note'] ?? ''));
                $text = 'Your event was not published.' . ($reason === '' ? '' : "\nReason: " . $reason);
                $this->mailer->enqueue(new OutboundEmail(
                    $submitter, 'Your event was not published', nl2br(esc_html($text)),
                    $text, MailPriority::APPROVER_OR_CHANGE, 'approval-rejected:' . $binding->subjectId
                ));
            }
            return new ActionTokenOutcome('The event was rejected. Thank you.');
        }
        try {
            $eventId = $this->publisher->publish($binding->subjectId);
        } catch (DomainException $failure) {
            throw new RuntimeException('Approval was recorded, but publication needs operator attention.', 0, $failure);
        }
        $url = get_permalink($eventId);
        if (! is_string($url) || $url === '') {
            throw new RuntimeException('The published event permalink is unavailable.');
        }
        if ($submitter !== null) {
            $this->mailer->enqueue(new OutboundEmail(
                $submitter, 'Your event is now live',
                '<p>Your event is now live: <a href="' . esc_url($url) . '">View the event</a></p>',
                "Your event is now live:\n" . $url, MailPriority::APPROVER_OR_CHANGE, 'approval-live:' . $binding->subjectId
            ));
        }
        return new ActionTokenOutcome('The event was approved and published.', [$url]);
    }

    /** @param array<string, mixed> $row */
    private function decision(array $row): ?string
    {
        if (empty($row['decided_at']) || empty($row['decided_by'])) {
            return null;
        }
        return 'Already ' . ($row['status'] === 'rejected' ? 'rejected' : 'approved')
            . ' by ' . $row['decided_by'] . ' at ' . $row['decided_at'] . ' UTC.';
    }
}
