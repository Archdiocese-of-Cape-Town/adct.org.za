<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Matching\MatchReviewPolicy;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\FollowUpRepository;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobState;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * ADR 0008 point 9: one reminder per idle item and approver. It reuses the approve/reject/edit
 * tokens, whose handlers re-check the approver at act time, and "never twice" is the mail queue's
 * unique (recipient, group_key) index.
 */
final class ApprovalReminderJob extends Job
{
    use ApprovalSql;

    private const BATCH_SIZE = 20;

    /** @var callable(): ApprovalReminderSettings */
    private $settingsProvider;

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly ApprovalRecipients $recipients,
        private readonly ActionTokenService $tokens,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepository $queue,
        private readonly FollowUpRepository $followUps,
        private readonly ClockInterface $clock,
        callable $settingsProvider
    ) {
        $this->settingsProvider = $settingsProvider;
        parent::__construct('monitoring', 'Send approval reminders', 86400);
    }

    public function isDue(DateTimeImmutable $now, JobState $state): bool
    {
        return $this->settings()->enabled && parent::isDue($now, $state);
    }

    public function beginRun(): void
    {
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $settings = $this->settings();
        if (! $settings->enabled) {
            return JobStepResult::completeAt(null);
        }
        $after = ctype_digit($checkpoint ?? '') ? (int) $checkpoint : 0;
        // A literal cutoff keeps the filtering in the index, with no date maths in SQL.
        $cutoff = $this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'))
            ->modify('-' . $settings->days . ' days')->format('Y-m-d H:i:s');
        $candidates = $this->rows($this->database->prepare(
            'SELECT c.id, c.parish_id, c.status, c.decided_at FROM'
            . ' ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' WHERE c.id > %d AND c.status = %s AND c.approved_by IS NULL AND c.decided_at IS NULL'
            . ' AND c.updated_at < %s ORDER BY c.id ASC LIMIT %d',
            $after, 'awaiting_approval', $cutoff, self::BATCH_SIZE
        ));
        if ($candidates === []) {
            return $after === 0 ? null : JobStepResult::completeAt(null);
        }
        foreach ($candidates as $candidate) {
            $after = (int) $candidate['id'];
            // A decision can land between the scan and the send.
            if ((string) ($candidate['status'] ?? '') === 'awaiting_approval' && ($candidate['decided_at'] ?? null) === null) {
                $this->remind($after, $settings->days);
            }
        }
        return JobStepResult::continueAt((string) $after);
    }

    private function remind(int $candidateId, int $days): void
    {
        $event = $this->rows($this->database->prepare(
            'SELECT c.id, c.parish_id, c.status, c.approved_by, c.decided_at,'
            . ' c.fields, c.notes, c.message_id, c.match_kind,'
            . ' COALESCE(m.sender_email, c.confirmed_by) AS sender_email, m.sender_name, p.name AS parish_name'
            . ' FROM ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' LEFT JOIN ' . $this->table('adct_pi_inbound_messages') . ' m ON m.id = c.message_id'
            . ' LEFT JOIN ' . $this->table('adct_pi_parishes') . ' p ON p.id = c.parish_id'
            . ' WHERE c.id = %d LIMIT 1',
            $candidateId
        ))[0] ?? null;
        // Re-read at send time: the item may have been decided or moved parish since the scan.
        if ($event === null
            || ($event['status'] ?? null) !== 'awaiting_approval'
            || ($event['approved_by'] ?? null) !== null
            || ($event['decided_at'] ?? null) !== null) {
            return;
        }
        $parishId = (int) ($event['parish_id'] ?? 0) ?: null;
        $fields = json_decode((string) $event['fields'], true);
        if (! is_array($fields)) {
            throw new RuntimeException('An approval candidate has invalid preview fields.');
        }
        // Still waiting on a manual match decision: not ready for an approver.
        if (MatchReviewPolicy::requiresManualReview($fields)) {
            return;
        }
        $title = is_string($fields['title'] ?? null) && trim($fields['title']) !== '' ? $fields['title'] : 'Untitled event';
        $summary = ApprovalPreview::lines($fields, $event['parish_name'] ?? null, ['event_date', 'event_time', 'venue']);
        $summary[] = ApprovalPreview::submittedBy($event['sender_email'] ?? null, $event['sender_name'] ?? null);
        $intro = 'This event has been waiting for a decision for ' . $days . ' days.';
        // Approve and Edit only work for a new event (ApprovalDecisionHandler, ApprovalEditHandler); a change to a
        // published event is decided from the approval queue, so the email offers only what its links can do.
        $newEvent = ($event['match_kind'] ?? null) === 'new';
        if (! $newEvent) {
            $intro .= ' It changes or duplicates an event that is already published, so to approve or edit it, open the approval queue.';
        }

        // Always sent straight away: a reminder is about one item, so there is no digest to fold it into.
        foreach ($this->recipients->forParish($parishId) as $email => $recipient) {
            // This mail row is what makes the links valid (ApprovalSql::entitled), so the key must match it.
            $key = self::reminderGroupKey($candidateId, $email);
            if (! $recipient['reminders'] || $this->queue->findByRecipientAndGroupKey($email, $key) !== null) {
                continue;
            }
            [$text, $html] = ApprovalPreview::section(
                $title, [implode("\n", $summary)], ApprovalPreview::links($this->tokens, $candidateId, $email, $newEvent)
            );
            $this->mailer->enqueue(new OutboundEmail(
                $email, 'Still waiting for your approval: ' . $title,
                '<p>' . esc_html($intro) . '</p>' . $html, $title . "\n\n" . $intro . "\n\n" . $text,
                MailPriority::REMINDER_OR_DIGEST, $key
            ));
            $this->followUps->record(
                $parishId, FollowUpRepository::KIND_APPROVAL_REMINDER, FollowUpRepository::CHANNEL_EMAIL,
                'candidate ' . $candidateId, null, 'queued'
            );
        }
    }

    private function settings(): ApprovalReminderSettings
    {
        $settings = ($this->settingsProvider)();
        if (! $settings instanceof ApprovalReminderSettings) {
            throw new RuntimeException('The approval reminder settings provider returned an invalid value.');
        }
        return $settings;
    }
}
