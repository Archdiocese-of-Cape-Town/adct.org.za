<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Jobs;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Registers one ten-minute WP-Cron event per job; each job's own due check decides whether it works. */
final class JobScheduler
{
    public const CRON_SCHEDULE = 'adct_pi_every_ten_minutes';
    public const CRON_INTERVAL_SECONDS = 600;

    /** @var array<string, Job> */
    private array $jobsById = [];

    private bool $hooksRegistered = false;

    /** @param Job[] $jobs */
    public function __construct(
        array $jobs,
        private readonly JobRunner $runner,
        private readonly JobStateStore $stateStore,
        private readonly ClockInterface $clock
    ) {
        foreach ($jobs as $job) {
            if (! $job instanceof Job) {
                throw new InvalidArgumentException('Every scheduled job must extend Job.');
            }

            $jobId = $job->id();

            if (isset($this->jobsById[$jobId])) {
                throw new InvalidArgumentException('Scheduled job IDs must be unique.');
            }

            $this->jobsById[$jobId] = $job;
        }
    }

    public function registerHooks(): void
    {
        if ($this->hooksRegistered) {
            return;
        }

        add_filter('cron_schedules', [$this, 'registerCronSchedule']);

        foreach ($this->jobsById as $jobId => $job) {
            add_action($this->cronHook($jobId), function () use ($jobId, $job): void {
                $this->runScheduledJob($jobId, $job);
            });
        }

        add_action('init', [$this, 'scheduleMissingEvents']);
        $this->hooksRegistered = true;
    }

    /**
     * @param array<string, array<string, int|string>> $schedules
     * @return array<string, array<string, int|string>>
     */
    public function registerCronSchedule(array $schedules): array
    {
        $schedules[self::CRON_SCHEDULE] = [
            'interval' => self::CRON_INTERVAL_SECONDS,
            'display' => 'Every 10 minutes',
        ];

        return $schedules;
    }

    public function scheduleMissingEvents(): void
    {
        foreach (array_keys($this->jobsById) as $jobId) {
            try {
                $hook = $this->cronHook($jobId);

                if (wp_next_scheduled($hook) !== false) {
                    continue;
                }

                $scheduled = wp_schedule_event(
                    $this->clock->now()->getTimestamp() + self::CRON_INTERVAL_SECONDS,
                    self::CRON_SCHEDULE,
                    $hook,
                    [],
                    true
                );

                if (is_wp_error($scheduled) || $scheduled === false) {
                    throw new RuntimeException('WP-Cron did not accept the scheduled event.');
                }
            } catch (Throwable $failure) {
                $this->logFailure(
                    'Unable to schedule job "' . $jobId . '" (' . get_class($failure) . ').'
                );
            }
        }
    }

    public function clearScheduledEvents(): void
    {
        foreach (array_keys($this->jobsById) as $jobId) {
            try {
                $cleared = wp_clear_scheduled_hook($this->cronHook($jobId));

                if ($cleared === false) {
                    $this->logFailure('Unable to clear the scheduled hook for job "' . $jobId . '".');
                }
            } catch (Throwable $failure) {
                $this->logFailure(
                    'Unable to clear the scheduled hook for job "' . $jobId . '" (' . get_class($failure) . ').'
                );
            }
        }
    }

    /** @return Job[] */
    public function registeredJobs(): array
    {
        return array_values($this->jobsById);
    }

    public function findJob(string $jobId): ?Job
    {
        return $this->jobsById[$jobId] ?? null;
    }

    public function cronHook(string $jobId): string
    {
        return 'adct_pi_job_' . $jobId;
    }

    private function runScheduledJob(string $jobId, Job $job): void
    {
        try {
            $result = $this->runner->run($job, false, null, null, 'cron');

            if ($result->status === JobRunStatus::FAILED) {
                $this->logFailure('Scheduled job "' . $jobId . '" failed; see the Scheduled jobs screen.');
            }
        } catch (Throwable $failure) {
            $this->logFailure(
                'Unable to run scheduled job "' . $jobId . '" (' . get_class($failure) . ').'
            );

            try {
                $state = $this->stateStore->load($jobId);
                $failedState = $state->withRunFailed(
                    $this->clock->now(),
                    $state->itemsProcessed,
                    $failure->getMessage()
                );
                $this->stateStore->save($jobId, $failedState);
            } catch (Throwable $recordFailure) {
                $this->logFailure(
                    'Unable to record the failure for job "' . $jobId . '" ('
                    . get_class($recordFailure) . ').'
                );
            }
        }
    }

    private function logFailure(string $message): void
    {
        error_log('[ADCT Parish Intake] ' . $message);
    }
}
