<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Support\Text;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepositoryInterface;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\WordPress\Auth\NotifyModeChangeHandler;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryApproverRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;

/**
 * Emails each approver of a confirmed event (ADR 0008 point 8): one message per item, or one daily
 * digest. `adct_pi_approval_notices` records who was told; one mail per recipient per run.
 */
final class ApprovalNoticeJob extends Job
{
    use ApprovalSql;

    private const BATCH_SIZE = 20;

    /** Digest mail waits for this local hour, so "daily" means one message a day. */
    public const DEFAULT_DIGEST_HOUR = 7;

    /** @var array<string, true> */
    private array $notifiedThisRun = [];

    public function __construct(
        private readonly DatabaseConnectionInterface $database,
        private readonly ApprovalRecipients $recipients,
        private readonly ActionTokenService $tokens,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepositoryInterface $queue,
        private readonly ClockInterface $clock,
        private readonly DeaneryApproverRepository $approvers,
        private readonly int $digestHour = self::DEFAULT_DIGEST_HOUR
    ) {
        if ($digestHour < 0 || $digestHour > 23) {
            throw new InvalidArgumentException('The digest hour must be between 0 and 23.');
        }
        parent::__construct('queue_approval_notices', 'Queue approver decisions and digests', 600);
    }

    public function digestOpen(DateTimeImmutable $localNow): bool
    {
        return (int) $localNow->format('G') >= $this->digestHour;
    }

    public function beginRun(): void
    {
        $this->notifiedThisRun = [];
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $pending = $this->rows(
            'SELECT group_key, recipient FROM ' . $this->table('adct_pi_approval_notices')
            . ' WHERE queued_at IS NULL ORDER BY id ASC LIMIT 1'
        );
        if ($pending !== []) {
            if (isset($this->notifiedThisRun[$pending[0]['recipient']])) {
                return JobStepResult::completeAt(null);
            }
            $this->deliver($pending[0]['group_key'], $pending[0]['recipient']);
            return JobStepResult::continueAt($checkpoint);
        }

        $after = ctype_digit($checkpoint ?? '') ? (int) $checkpoint : 0;
        $candidates = $this->rows($this->database->prepare(
            'SELECT c.* FROM ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' WHERE c.id > %d AND c.status = %s AND c.approved_by IS NULL AND c.match_kind = %s'
            . ' ORDER BY c.id ASC LIMIT %d',
            $after, 'awaiting_approval', 'new', self::BATCH_SIZE
        ));
        if ($candidates === []) {
            return $after === 0 ? null : JobStepResult::completeAt(null);
        }
        $grouped = [];
        $deferred = false;
        $localNow = $this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'));
        foreach ($candidates as $candidate) {
            $id = $after = (int) $candidate['id'];
            $fields = json_decode((string) ($candidate['fields'] ?? ''), true);
            if (! is_array($fields)) {
                throw new RuntimeException('An approval candidate has invalid preview fields.');
            }
            if ($this->needsManualReview($candidate, $fields)) {
                continue;
            }
            try {
                $recipients = $this->recipients->forParish($candidate['parish_id'] === null ? null : (int) $candidate['parish_id']);
            } catch (OutOfBoundsException) {
                // The parish went away after intake: skip it rather than stall every later candidate.
                error_log('[ADCT Parish Intake] Approval notice skipped candidate ' . $id . ': its parish no longer exists.');
                continue;
            }
            foreach ($recipients as $email => $recipient) {
                if ($this->rows($this->database->prepare(
                    'SELECT id FROM ' . $this->table('adct_pi_approval_notices') . ' WHERE candidate_id = %d AND recipient = %s LIMIT 1',
                    $id, $email
                )) !== []) {
                    continue;
                }
                $digest = $recipient['mode'] === Approver::NOTIFY_DIGEST;
                // One mail per recipient per run, and digests wait for the digest hour; a later run picks these up.
                if (isset($this->notifiedThisRun[$email]) || ($digest && ! $this->digestOpen($localNow))) {
                    $deferred = true;
                    continue;
                }
                $hash = substr(hash('sha256', $email), 0, 24);
                $key = $digest
                    ? 'approval-digest:' . $localNow->format('Ymd') . ':' . $hash
                    : ($grouped[$email] ?? 'approval:' . $id . ':' . $hash);
                if ($digest && $this->queue->findByRecipientAndGroupKey($email, $key) !== null) {
                    continue;
                }
                $grouped[$email] = $key;
                $this->execute($this->database->prepare(
                    'INSERT INTO ' . $this->table('adct_pi_approval_notices')
                    . ' (candidate_id,recipient,group_key,notify_mode,created_at,updated_at) VALUES (%d,%s,%s,%s,%s,%s)',
                    $id, $email, $key, $recipient['mode'], $this->utcNow(), $this->utcNow()
                ));
            }
        }
        foreach ($grouped as $email => $key) {
            $this->deliver($key, $email);
        }
        return $deferred ? JobStepResult::completeAt(null) : JobStepResult::continueAt((string) $after);
    }

    private function deliver(string $key, string $email): void
    {
        $this->notifiedThisRun[$email] = true;
        $notices = $this->rows($this->database->prepare(
            'SELECT n.candidate_id, n.notify_mode, c.fields, c.notes, c.message_id,'
            . ' m.sender_email, m.sender_name, p.name AS parish_name'
            . ' FROM ' . $this->table('adct_pi_approval_notices') . ' n'
            . ' JOIN ' . $this->table('adct_pi_event_candidates') . ' c ON c.id = n.candidate_id'
            . ' LEFT JOIN ' . $this->table('adct_pi_inbound_messages') . ' m ON m.id = c.message_id'
            . ' LEFT JOIN ' . $this->table('adct_pi_parishes') . ' p ON p.id = c.parish_id'
            . ' WHERE n.group_key = %s AND n.recipient = %s AND n.queued_at IS NULL'
            . ' ORDER BY n.candidate_id ASC LIMIT %d',
            $key, $email, self::BATCH_SIZE
        ));
        if ($notices === []) {
            return;
        }
        if ($this->queue->findByRecipientAndGroupKey($email, $key) === null) {
            $text = "Events awaiting your decision:\n\n";
            $html = '<p>Events awaiting your decision:</p>';
            foreach ($notices as $notice) {
                $fields = json_decode((string) $notice['fields'], true);
                if (! is_array($fields)) {
                    throw new RuntimeException('An approval candidate has invalid preview fields.');
                }
                $notes = ApprovalPreview::notes($notice['notes'] ?? null);
                $warning = in_array('unknown_sender', $notes, true)
                    ? 'WARNING: Unknown sender. Verify the parish before approving.' : '';
                if (in_array('dmarc_fail', $notes, true)) {
                    $warning .= ' WARNING: Reported DMARC failure.';
                }
                foreach (ApprovalPreview::unreadable($notes) as $unreadable) {
                    $warning .= ' WARNING: ' . $unreadable;
                }
                // #170: who sent it is identity only; the warnings are the whole trust signal.
                $lines = ApprovalPreview::lines($fields, $notice['parish_name'] ?? null);
                $lines[] = 'Submitted by: ' . self::displayAddress($notice['sender_email'] ?? null)
                    . ' (' . self::displayName($notice['sender_name'] ?? null) . ')';
                if ($warning !== '') {
                    $lines[] = $warning;
                }
                [$itemText, $itemHtml] = ApprovalPreview::section(
                    is_string($fields['title'] ?? null) ? $fields['title'] : 'Untitled event',
                    $lines,
                    ApprovalPreview::links($this->tokens, (int) $notice['candidate_id'], $email)
                );
                $text .= $itemText . "\n";
                $html .= '<section>' . $itemHtml . '</section>';
            }
            $digest = $notices[0]['notify_mode'] === Approver::NOTIFY_DIGEST;
            // #169: only per-item mail offers the switch to a digest, and only when there is an account to bind it to.
            $binding = $digest ? null : $this->notifyModeBindingFor($email);
            if ($binding !== null) {
                $settingsUrl = ActionTokenEndpoint::urlForToken($this->tokens->issue($binding)->token());
                $text = 'Change how often we email you: ' . $settingsUrl . "\n\n" . $text;
                $html = '<p><a href="' . esc_url($settingsUrl) . '">' . esc_html('Change how often we email you') . '</a></p>' . $html;
            }
            $this->mailer->enqueue(new OutboundEmail(
                $email, $digest ? 'Your daily event approvals' : 'Events awaiting your approval', $html, $text,
                $digest ? MailPriority::REMINDER_OR_DIGEST : MailPriority::APPROVER_OR_CHANGE, $key
            ));
        }
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_approval_notices') . ' SET queued_at = %s, updated_at = %s'
            . ' WHERE group_key = %s AND recipient = %s AND queued_at IS NULL',
            $this->utcNow(), $this->utcNow(), $key, $email
        ));
    }

    /** A header we did not write: bounded, one line, and "no name supplied" rather than a trust-laden "Unknown". */
    private static function displayName(mixed $name): string
    {
        $first = is_string($name) && trim($name) !== '' ? (Text::lines(ApprovalPreview::shorten($name))[0] ?? '') : '';
        return $first === '' ? 'no name supplied' : ApprovalPreview::shorten($first);
    }

    /** Lowercased when valid; an invalid address is shown as it arrived, since it is evidence. */
    private static function displayAddress(mixed $address): string
    {
        $parsed = is_string($address) ? trim($address) : '';
        if ($parsed === '') {
            return 'Unknown';
        }
        return filter_var($parsed, FILTER_VALIDATE_EMAIL) === false ? $parsed : strtolower($parsed);
    }

    /**
     * The CHANGE_NOTIFY_MODE binding: the user comes from the live deanery assignment keyed on the
     * notice address, the bound email is the account's (the handler re-resolves from it), and an
     * address shared by several approvers gets no link rather than a guess.
     */
    private function notifyModeBindingFor(string $email): ?ActionTokenBinding
    {
        $userIds = $this->approvers->findLiveWpUserIdsByNoticeEmail($email);
        $user = count($userIds) === 1 ? get_userdata($userIds[0]) : null;
        if (! $user instanceof \WP_User || $user->user_email === '') {
            return null;
        }
        return new ActionTokenBinding(
            ActionTokenPurpose::CHANGE_NOTIFY_MODE, NotifyModeChangeHandler::SUBJECT_TYPE, $userIds[0], $user->user_email
        );
    }
}
