<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Events\ChangeDiff;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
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
use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use DateTimeImmutable;
use DateTimeZone;
use OutOfBoundsException;

/**
 * Mails each published change to the parish's approvers, per item or in the daily digest per their notify
 * mode, with Revert and Unpublish links (ADR 0008 point 4). event_changes.notified_at is stamped once the
 * whole recipient set has been offered; a crash before the stamp re-offers and the queue's group key
 * collapses the duplicate. revert/unpublish rows are undos and are stamped without mail. The links grant
 * nothing: the handlers re-check the presser's role.
 */
final class ChangeNoticeJob extends Job
{
    use EventTrail;

    private const BATCH_SIZE = 20;
    public const DEFAULT_DIGEST_HOUR = 7;
    private const UNANNOUNCED = ['revert', 'unpublish'];

    /** @var array<string, true> one message per recipient per run (ADR 0011 hourly cap) */
    private array $notifiedThisRun = [];

    public function __construct(
        private readonly DatabaseConnectionInterface $database,
        private readonly ApprovalRecipients $recipients,
        private readonly ActionTokenService $tokens,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepositoryInterface $queue,
        private readonly ClockInterface $clock,
        private readonly int $digestHour = self::DEFAULT_DIGEST_HOUR
    ) {
        if ($digestHour < 0 || $digestHour > 23) {
            throw new \InvalidArgumentException('The digest hour must be between 0 and 23.');
        }
        parent::__construct('queue_change_notices', 'Queue event change notices and digests', 600);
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
        $after = ctype_digit($checkpoint ?? '') ? (int) $checkpoint : 0;
        $changes = $this->rows($this->database->prepare(
            'SELECT ch.id, ch.event_id, ch.candidate_id, ch.actor, ch.kind,'
            . ' ch.before_payload, ch.after_payload, ch.created_at,'
            . ' ch.notified_at, c.parish_id AS candidate_parish_id,'
            . ' meta.meta_value AS event_parish_id'
            . ' FROM ' . $this->table('adct_pi_event_changes') . ' ch'
            . ' LEFT JOIN ' . $this->table('adct_pi_event_candidates') . ' c ON c.id = ch.candidate_id'
            . ' LEFT JOIN ' . $this->table('postmeta') . ' meta ON meta.post_id = ch.event_id'
            . " AND meta.meta_key = 'parish_id'"
            . ' WHERE ch.id > %d AND ch.notified_at IS NULL'
            . ' ORDER BY ch.id ASC LIMIT %d',
            $after,
            self::BATCH_SIZE
        ));
        if ($changes === []) {
            return $after === 0 ? null : JobStepResult::completeAt(null);
        }

        $localNow = $this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'));
        $outbox = [];
        $complete = [];
        foreach ($changes as $change) {
            // Every row is visited so the checkpoint moves; only a fully offered one is stamped.
            $after = (int) $change['id'];
            $complete[$after] = $this->plan($change, $localNow, $outbox);
        }
        foreach ($outbox as $email => $mail) {
            $this->send($email, $mail['digest'], $mail['key'], $mail['changes']);
            $this->notifiedThisRun[$email] = true;
        }

        $deferred = false;
        foreach ($complete as $id => $done) {
            if (! $done) {
                $deferred = true;
                continue;
            }
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $this->exec($this->database->prepare(
                'UPDATE ' . $this->table('adct_pi_event_changes')
                . ' SET notified_at = %s, updated_at = %s WHERE id = %d AND notified_at IS NULL',
                $now,
                $now,
                $id
            ));
        }

        return $deferred ? JobStepResult::completeAt(null) : JobStepResult::continueAt((string) $after);
    }

    /**
     * Put one change in each recipient's outgoing mail; true when every recipient is accounted for.
     * A digest recipient gets all of today's changes in one message; a change arriving after today's
     * digest went waits for tomorrow's rather than being stamped unsent.
     *
     * @param array<string, mixed> $change
     * @param array<string, array{digest: bool, key: string, changes: list<array<string, mixed>>}> $outbox
     */
    private function plan(array $change, DateTimeImmutable $localNow, array &$outbox): bool
    {
        if (in_array($change['kind'] ?? '', self::UNANNOUNCED, true)) {
            return true;
        }

        $parishId = (int) ($change['candidate_parish_id'] ?? 0);
        if ($parishId < 1) {
            $raw = is_string($change['event_parish_id'] ?? null) ? trim($change['event_parish_id']) : '';
            $parishId = ctype_digit($raw) ? (int) $raw : 0;
        }
        try {
            $recipients = $this->recipients->forParish($parishId > 0 ? $parishId : null);
        } catch (OutOfBoundsException) {
            // The parish is gone: nobody to notify, and the rest of the batch must still go.
            error_log('[ADCT Parish Intake] Change notice skipped change ' . (int) $change['id'] . ': its parish no longer exists.');
            return true;
        }

        $complete = true;
        foreach ($recipients as $email => $recipient) {
            $digest = $recipient['mode'] === Approver::NOTIFY_DIGEST;
            if ($digest && ($outbox[$email]['digest'] ?? false)) {
                $outbox[$email]['changes'][] = $change;
                continue;
            }
            if (isset($outbox[$email]) || isset($this->notifiedThisRun[$email]) || ($digest && ! $this->digestOpen($localNow))) {
                $complete = false; // one message per recipient per run; digests wait for their hour
                continue;
            }
            $hash = substr(hash('sha256', $email), 0, 24);
            $key = $digest ? 'change-digest:' . $localNow->format('Ymd') . ':' . $hash : 'change:' . (int) $change['id'] . ':' . $hash;
            $queued = $this->queue->findByRecipientAndGroupKey($email, $key);
            if ($queued === null) {
                $outbox[$email] = ['digest' => $digest, 'key' => $key, 'changes' => [$change]];
            } elseif ($digest && preg_match('/^' . preg_quote(self::marker($change), '/') . '$/m', $queued->email->textBody) !== 1) {
                $complete = false; // today's digest went without it
            }
            // Otherwise an earlier run queued it before a crash stopped the stamp; it is not this run's message.
        }

        return $complete;
    }

    /** @param list<array<string, mixed>> $changes */
    private function send(string $email, bool $digest, string $key, array $changes): void
    {
        $text = '';
        $html = '';
        foreach ($changes as $change) {
            $paragraphs = $digest ? [self::marker($change)] : [];
            if (is_string($change['actor'] ?? null) && $change['actor'] !== '') {
                $paragraphs[] = 'Changed by: ' . preg_replace('/\R/u', ' ', $change['actor']);
            }
            $paragraphs[] = 'Event ' . (int) ($change['event_id'] ?? 0) . ' on the events page has been changed.';
            $before = ChangeDiff::decode($change['before_payload'] ?? null);
            $after = ChangeDiff::decode($change['after_payload'] ?? null);
            $summary = ChangeDiff::describe($before['snapshot'], $after['snapshot']);
            if ($summary !== '') {
                array_push($paragraphs, 'What changed:', ...explode("\n", $summary));
            }
            if (! $before['ok'] || ! $after['ok']) {
                $paragraphs[] = 'NOTE: the before and after details of this change could not be read.';
            }

            $text .= implode("\n", $paragraphs) . "\n\n";
            $html .= '<section>';
            foreach ($paragraphs as $line) {
                $html .= '<p>' . esc_html($line) . '</p>';
            }
            foreach (['Revert this change' => ActionTokenPurpose::REVERT_CHANGE, 'Unpublish this event' => ActionTokenPurpose::UNPUBLISH_EVENT] as $label => $purpose) {
                $url = ActionTokenEndpoint::urlForToken($this->tokens->issue(new ActionTokenBinding(
                    $purpose,
                    ChangeRemedyHandler::SUBJECT_TYPE,
                    (int) $change['id'],
                    $email
                ))->token());
                $text .= $label . ': ' . $url . "\n";
                $html .= '<p><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></p>';
            }
            $text .= "\n";
            $html .= '</section>';
        }

        $this->mailer->enqueue(new OutboundEmail(
            $email,
            $digest ? 'Your daily event change notices' : 'An event you look after has changed',
            $html,
            rtrim($text) . "\n",
            $digest ? MailPriority::REMINDER_OR_DIGEST : MailPriority::APPROVER_OR_CHANGE,
            $key
        ));
    }

    /** A digest section's own first line; user values never start a line, so a re-run can tell what today's digest lists. */
    private static function marker(array $change): string
    {
        return 'Change #' . (int) $change['id'];
    }
}
