<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Intake\SourceRepository;
use InvalidArgumentException;
use Throwable;

/** Emails the administrators, at most once a day per incident, when jobs, sources or cron stop working. */
final class HealthAlerts
{
    public const FAILURE_THRESHOLD = 3;
    public const STALL_SECONDS = 8100;
    public const RATE_LIMIT_SECONDS = 86400;
    private const STARTED_OPTION = 'adct_pi_health_started_at';

    public function __construct(
        private readonly JobScheduler $scheduler,
        private readonly JobStateStore $states,
        private readonly SourceRepository $sources,
        private readonly MailerInterface $mailer,
        private readonly ClockInterface $clock
    ) {
    }

    public function check(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $started = get_option(self::STARTED_OPTION, false);
        if ($started === false) {
            add_option(self::STARTED_OPTION, $now, '', false);
            $started = get_option(self::STARTED_OPTION);
        }
        if (! is_numeric($started)) {
            throw new InvalidArgumentException('The intake health start time is invalid.');
        }

        foreach ($this->scheduler->registeredJobs() as $job) {
            $this->notifyIfNeeded(
                'job_' . $job->id(),
                $this->states->load($job->id())->consecutiveFailures >= self::FAILURE_THRESHOLD,
                'A Parish Intake background job has failed repeatedly.',
                $now
            );
        }
        foreach ($this->sources->findHealthFailureCounts() as $row) {
            $this->notifyIfNeeded(
                'source_' . (int) $row['id'],
                (int) $row['consecutive_failures'] >= self::FAILURE_THRESHOLD,
                'A Parish Intake source has failed repeatedly.',
                $now
            );
        }
        $this->notifyIfNeeded('cron', $now - $this->latestRun((int) $started) > self::STALL_SECONDS,
            "Background jobs haven't run for more than 2 hours 15 minutes.", $now);
    }

    public function isStalled(): bool
    {
        $started = get_option(self::STARTED_OPTION, false);

        return $started !== false
            && $this->clock->now()->getTimestamp() - $this->latestRun((int) $started) > self::STALL_SECONDS;
    }

    /** The latest job run, or the first health check when no job has run since. */
    private function latestRun(int $started): int
    {
        foreach ($this->scheduler->registeredJobs() as $job) {
            $started = max($started, $this->states->load($job->id())->lastRunAt?->getTimestamp() ?? 0);
        }

        return $started;
    }

    private function notifyIfNeeded(string $key, bool $failing, string $message, int $now): void
    {
        $incident = 'adct_pi_health_incident_' . $key;
        $lastAlert = 'adct_pi_health_alerted_' . $key;
        if (! $failing) {
            delete_option($incident);
            return;
        }
        if (! add_option($incident, $now, '', false)) {
            return;
        }
        $previous = (int) get_option($lastAlert, 0);
        if ($previous > 0 && $now - $previous < self::RATE_LIMIT_SECONDS) {
            delete_option($incident);
            return;
        }
        try {
            foreach ($this->recipients() as $recipient) {
                $this->mailer->enqueue(new OutboundEmail(
                    $recipient,
                    'Parish Intake needs attention',
                    '',
                    $message . "\n\nOpen Parish Intake > Health to see what to do: "
                        . admin_url('admin.php?page=adct-parish-intake-health'),
                    MailPriority::APPROVER_OR_CHANGE,
                    'health:' . $key . ':' . $now
                ));
            }
            update_option($lastAlert, $now, false);
        } catch (Throwable $failure) {
            delete_option($incident);
            throw $failure;
        }
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $configured = defined('ADCT_PI_HEALTH_ALERT_EMAILS')
            ? constant('ADCT_PI_HEALTH_ALERT_EMAILS')
            : [get_option('admin_email')];
        if (! is_array($configured) || $configured === []) {
            throw new InvalidArgumentException('Configure one or more health alert administrator emails.');
        }
        foreach ($configured as $email) {
            if (! is_string($email) || ! is_email($email)) {
                throw new InvalidArgumentException('A configured health alert administrator email is invalid.');
            }
        }

        return array_values(array_unique(array_map('strtolower', $configured)));
    }
}
