<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\ParishCadence;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobState;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * ADR 0030: a daily "any events coming up?" email to the contacts of overdue parishes. Off unless the site switch
 * and the parish's own switch are both on; at most one reminder per parish per cadence period and minimum gap,
 * enforced by the follow-up log; low priority, and the queue's (recipient, group key) index stops a same-day repeat.
 * Each step reads 10 parishes in id order, so a run stays short and resumes from its checkpoint.
 */
final class ParishReminderJob extends Job
{
    private const BATCH_SIZE = 10;
    private const MAX_RECIPIENTS = 5;

    /** @var callable(): ParishReminderSettings */
    private $settingsProvider;

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepository $queue,
        private readonly FollowUpRepository $followUps,
        private readonly AuditLogRepository $audit,
        private readonly ClockInterface $clock,
        callable $settingsProvider
    ) {
        $this->settingsProvider = $settingsProvider;
        parent::__construct('parish_reminders', 'Remind overdue parishes', 86400);
    }

    public function isDue(DateTimeImmutable $now, JobState $state): bool
    {
        return $this->settings()->enabled && parent::isDue($now, $state);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        $settings = $this->settings();
        if (! $settings->enabled) {
            return JobStepResult::completeAt(null);
        }
        $after = ctype_digit($checkpoint ?? '') ? (int) $checkpoint : 0;
        $parishes = $this->rows($this->database->prepare(
            'SELECT p.id, p.name, p.expected_cadence_days, p.last_received_at, p.created_at,'
            . ' (SELECT MAX(f.sent_at) FROM ' . $this->table('adct_pi_follow_ups') . ' f WHERE f.parish_id = p.id AND f.kind = %s) AS last_reminder_at'
            . ' FROM ' . $this->table('adct_pi_parishes') . ' p'
            . " WHERE p.id > %d AND p.status = 'active' AND p.reminders_enabled = 1 ORDER BY p.id ASC LIMIT %d",
            FollowUpRepository::KIND_INACTIVITY_REMINDER, $after, self::BATCH_SIZE
        ));
        if ($parishes === []) {
            return $after === 0 ? null : JobStepResult::completeAt(null);
        }
        $now = $this->clock->now();
        foreach (ParishCadence::overdue($parishes, $now, $settings->defaultCadenceDays) as $parish) {
            $lastReminder = isset($parish['last_reminder_at']) ? (string) $parish['last_reminder_at'] : null;
            if (ParishCadence::reminderAllowed($lastReminder, (int) $parish['cadence_days'], $settings->minimumGapDays, $now)) {
                $this->remind($parish, max((int) $parish['cadence_days'], $settings->minimumGapDays), $now);
            }
        }

        return JobStepResult::continueAt((string) (int) end($parishes)['id']);
    }

    /** @param array<string, mixed> $parish an overdue row from ParishCadence::overdue() */
    private function remind(array $parish, int $gapDays, DateTimeImmutable $now): void
    {
        $parishId = (int) $parish['id'];
        $name = (string) $parish['name'];
        // Only an explicit opt-in on a linked address: learned (`pending`) and blocked addresses never get one.
        $recipients = array_map(static fn (array $row): string => (string) $row['email'], $this->rows($this->database->prepare(
            'SELECT DISTINCT email FROM ' . $this->table('adct_pi_parish_contacts')
            . " WHERE parish_id = %d AND receives_reminders = 1 AND trust IN ('unknown', 'verified') ORDER BY email ASC LIMIT %d",
            $parishId, self::MAX_RECIPIENTS
        )));
        $last = (string) ($parish['last_received_at'] ?? '');
        $since = $last === ''
            ? 'We have not yet received any event notices from ' . $name . '.'
            : 'The last event notice we received from ' . $name . ' was on '
                . (new DateTimeImmutable($last, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('j F Y') . '.';
        $text = [
            'Hello,',
            $since,
            'If the parish has events coming up, please email the notice or your bulletin to the archdiocese events address as usual, '
                . 'so they can be listed on the events page. If you have a My events account, you can also add them there.',
            'If there is nothing to share, you can ignore this email. You will get at most one of these every ' . $gapDays . ' days. '
                . 'To stop them, ask the archdiocese office.',
        ];
        $key = 'parish-reminder:' . $parishId . ':' . $now->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
        $queued = 0;
        foreach ($recipients as $email) {
            try {
                if ($this->queue->findByRecipientAndGroupKey($email, $key) === null) {
                    $this->mailer->enqueue(new OutboundEmail(
                        $email,
                        'Any events coming up at ' . self::subjectName($name) . '?',
                        '<p>' . implode('</p><p>', array_map(static fn (string $line): string => esc_html($line), $text)) . '</p>',
                        implode("\n\n", $text),
                        MailPriority::REMINDER_OR_DIGEST,
                        $key
                    ));
                }
                ++$queued;
            } catch (InvalidArgumentException) {
                // An unusable stored address is skipped; the others still get theirs.
            }
        }
        $outcome = $queued > 0 ? FollowUpRepository::OUTCOME_QUEUED : FollowUpRepository::OUTCOME_NO_RECIPIENT;
        // Logged even with nobody to email, so the gap still applies and the report shows why nothing went out.
        $this->followUps->record(
            $parishId, FollowUpRepository::KIND_INACTIVITY_REMINDER, FollowUpRepository::CHANNEL_EMAIL,
            $queued . ' contact(s); ' . (int) $parish['days_overdue'] . ' day(s) overdue', null, $outcome
        );
        $this->audit->write('system', AuditAction::PARISH_REMINDED, AuditSubjectType::PARISH, $parishId, [
            'recipients' => $queued, 'days_overdue' => (int) $parish['days_overdue'], 'cadence_days' => (int) $parish['cadence_days'],
        ]);
    }

    /** A subject must be one line of at most 255 characters. */
    private static function subjectName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\p{Zl}\p{Zp}]+/u', ' ', $name));

        return $name === '' ? 'your parish' : mb_substr($name, 0, 200);
    }

    private function settings(): ParishReminderSettings
    {
        $settings = ($this->settingsProvider)();
        if (! $settings instanceof ParishReminderSettings) {
            throw new RuntimeException('The parish reminder settings provider returned an invalid value.');
        }

        return $settings;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('Overdue parishes could not be read.');
        }

        return array_values($rows);
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The database prefix is invalid.');
        }

        return '`' . $prefix . $suffix . '`';
    }
}
