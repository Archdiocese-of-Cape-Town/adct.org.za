<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
use ADCT\ParishIntake\Intake\MailboxCheckReport;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use DateTimeImmutable;

/** Each registered job's last run, success and error, with a nonce-guarded Run now per job. */
final class ScheduledJobsPage extends AdminScreen
{
    protected const CAPABILITY = Capabilities::VIEW_REPORTS;
    protected const DENIED = 'You do not have permission to view scheduled jobs.';
    protected const PAGE_SLUG = 'adct-parish-intake-jobs';
    private const RUN_CAPABILITY = Capabilities::MANAGE_SETTINGS;
    private const ACTION = 'adct_pi_run_job';
    private const NOTICES = [
        'locked' => ['notice-warning', 'Another run is already in progress; no work was started.'],
        'not_due' => ['notice-info', 'The job is not due yet.'],
        'completed' => ['notice-success', 'The job completed successfully.'],
        'time_budget_reached' => ['notice-warning', 'The job paused at its time budget. Its checkpoint was saved for the next run.'],
        'item_budget_reached' => ['notice-warning', 'The job paused at its item limit. Its checkpoint was saved for the next run.'],
        'lock_lost' => ['notice-error', 'The job stopped after its lock expired or was replaced. The last saved checkpoint is retained.'],
        'failed' => ['notice-error', 'The job failed. See Last error for details.'],
    ];

    public function __construct(
        private readonly JobScheduler $scheduler,
        private readonly JobRunner $runner,
        private readonly JobStateStore $stateStore
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Parish Intake Scheduled Jobs', 'Scheduled jobs', self::CAPABILITY, self::PAGE_SLUG, [$this, 'render']);
    }

    public function handleRunNow(): void
    {
        $this->requireCapability(self::RUN_CAPABILITY, 'You do not have permission to run scheduled jobs.');

        if (! isset($_POST['job_id']) || ! is_string($_POST['job_id'])) {
            wp_die(esc_html__('A scheduled job was not selected.', 'adct-parish-intake'), '', ['response' => 400]);
        }

        $jobId = sanitize_key(wp_unslash($_POST['job_id']));
        $job = $this->scheduler->findJob($jobId);

        if ($job === null) {
            wp_die(esc_html__('The selected scheduled job does not exist.', 'adct-parish-intake'), '', ['response' => 404]);
        }

        check_admin_referer(self::ACTION . '_' . $jobId);
        $result = $this->runner->run($job, true, null, null, JobRunner::MANUAL);
        $report = $job instanceof MailboxPollingJob && $result->status !== JobRunStatus::LOCKED ? $job->report() : null;
        $mailboxes = $report === null ? [] : ['adct_pi_mailboxes' => $report->toQuery()];
        $this->redirect(['adct_pi_job_id' => $jobId, 'adct_pi_job_result' => $result->status->value] + $mailboxes);
    }

    public function render(): void
    {
        $this->requireCapability();
        $jobs = $this->scheduler->registeredJobs();
        $canRun = current_user_can(self::RUN_CAPABILITY);
        ?>
        <div class="wrap">
            <h1>Parish Intake Scheduled Jobs</h1>
            <p>Jobs run in batches with a time limit, an item limit, and a saved checkpoint.<?php if ($canRun) : ?> Use <strong>Run now</strong> to start a job immediately.<?php endif; ?></p>
            <p>The framework heartbeat is only a scheduling check; it does not read mail, process events, or send email.</p>
            <?php if ($jobs === []) : ?>
                <p>No scheduled jobs are registered.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr>
                        <th scope="col">Job</th><th scope="col">Last run</th><th scope="col">Trigger</th><th scope="col">Last success</th>
                        <th scope="col">Last error</th><th scope="col">Items processed</th>
                        <?php if ($canRun) : ?><th scope="col">Action</th><?php endif; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($jobs as $job) : ?>
                            <?php $state = $this->stateStore->load($job->id()); ?>
                            <tr>
                                <td><strong><?php echo esc_html($job->label()); ?></strong><br /><code><?php echo esc_html($job->id()); ?></code></td>
                                <td><?php echo esc_html(self::date($state->lastRunAt)); ?></td>
                                <td><?php echo esc_html($state->lastTrigger ?? 'Not yet recorded'); ?></td>
                                <td><?php echo esc_html(self::date($state->lastSuccessAt)); ?></td>
                                <td>
                                    <?php if ($state->lastErrorMessage === null) : ?>
                                        None
                                    <?php else : ?>
                                        <?php echo esc_html($state->lastErrorMessage); ?><br />
                                        <span class="description"><?php echo esc_html(self::date($state->lastErrorAt)); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html((string) $state->itemsProcessed); ?></td>
                                <?php if ($canRun) : ?>
                                    <td>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>" />
                                            <input type="hidden" name="job_id" value="<?php echo esc_attr($job->id()); ?>" />
                                            <?php wp_nonce_field(self::ACTION . '_' . $job->id()); ?>
                                            <button class="button button-secondary" type="submit">Run now</button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /** The result of a Run now, on the screen it redirected back to. */
    public function renderResultNotice(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            return;
        }

        $jobId = sanitize_key($this->getText('adct_pi_job_id'));
        $status = JobRunStatus::tryFrom(sanitize_key($this->getText('adct_pi_job_result')));

        if ($status === null || $this->scheduler->findJob($jobId) === null) {
            return;
        }

        [$class, $message] = self::NOTICES[$status->value];
        $report = MailboxCheckReport::fromQuery($this->getText('adct_pi_mailboxes'));
        if ($report !== null) {
            // A run that finished without reading a mailbox is not a success.
            $class = $class === 'notice-success' && ! $report->isClean() ? 'notice-warning' : $class;
            $message = ($status === JobRunStatus::COMPLETED ? 'The mailbox job finished.' : $message) . ' ' . $report->sentence();
        }
        ?>
        <div class="notice <?php echo esc_attr($class); ?> is-dismissible">
            <p><?php echo esc_html($message); ?></p>
        </div>
        <?php
    }

    private static function date(?DateTimeImmutable $date): string
    {
        return $date === null ? 'Not yet recorded' : $date->format('Y-m-d H:i:s P');
    }
}
