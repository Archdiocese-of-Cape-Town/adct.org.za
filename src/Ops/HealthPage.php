<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\DeaneryRepository;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Http\ProviderUsage;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
use ADCT\ParishIntake\Infra\Mail\MailQueue;
use ADCT\ParishIntake\Intake\InboundMessageRepository;
use ADCT\ParishIntake\Intake\MailboxCheckReport;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderSettings;
use ADCT\ParishIntake\Review\ReviewQueueRepository;
use ADCT\ParishIntake\Intake\SourceRepository;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/** When intake last ran and what is waiting, with a Check now that runs the three intake jobs once. */
final class HealthPage extends AdminScreen
{
    public const SLUG = 'adct-parish-intake-health';
    protected const PAGE_SLUG = self::SLUG;
    private const ACTION = 'adct_pi_health_check_now';
    private const SOURCES_PER_PAGE = 100;

    /** Resolved on first use: the review queue needs WordPress, and the release check builds this without it. */
    private Closure $reviewQueue;

    /** @param callable(): ReviewQueueRepository $reviewQueue */
    public function __construct(
        private readonly JobScheduler $scheduler,
        private readonly JobRunner $runner,
        private readonly JobStateStore $states,
        private readonly SourceRepository $sources,
        private readonly MailboxRepository $mailboxes,
        private readonly InboundMessageRepository $inbound,
        private readonly MailQueue $mail,
        private readonly DeaneryRepository $deaneries,
        private readonly HealthAlerts $alerts,
        private readonly ClockInterface $clock,
        callable $reviewQueue,
        private readonly ?ProviderUsage $usage = null
    ) {
        $this->reviewQueue = Closure::fromCallable($reviewQueue);
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Parish Intake Health', 'Health', Capabilities::VIEW_REPORTS, self::SLUG, [$this, 'render']);
    }

    public function handleCheckNow(): void
    {
        $this->requireCapability(Capabilities::MANAGE_SETTINGS, 'You do not have permission to check intake now.');
        check_admin_referer(self::ACTION);
        $results = [];
        $mailboxes = [];
        foreach (['poll_mailboxes', 'process_inbound_messages', 'send_mail'] as $id) {
            $job = $this->scheduler->findJob($id);
            if ($job === null) {
                wp_die('An intake job is not registered.', '', ['response' => 500]);
            }
            $status = $this->runner->run($job, true, 25, 100, JobRunner::MANUAL)->status;
            $results[] = $status->value;
            $report = $job instanceof MailboxPollingJob && $status !== JobRunStatus::LOCKED ? $job->report() : null;
            if ($report !== null) {
                $mailboxes = ['mailboxes' => $report->toQuery()];
            }
        }
        $this->alerts->check();
        $this->redirect(['checked' => implode(',', $results)] + $mailboxes);
    }

    public function render(): void
    {
        $this->requireCapability(Capabilities::VIEW_REPORTS, 'You do not have permission to view intake health.');
        $requestedPage = $_GET['source_page'] ?? '1';
        if (! is_string($requestedPage) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $requestedPage) !== 1) {
            wp_die('The source page number is invalid.', '', ['response' => 400]);
        }
        $page = (int) $requestedPage;
        $queue = $this->inbound->healthStats();
        $mail = $this->mail->stats();
        $deaneries = array_filter(
            $this->deaneries->findAllWithActiveApproverCounts(),
            static fn (array $row): bool => $row['status'] === 'active' && (int) $row['active_approver_count'] === 0
        );
        $sources = $this->sources->findForAdmin([], self::SOURCES_PER_PAGE, ($page - 1) * self::SOURCES_PER_PAGE);
        $sourceCount = $this->sources->countForAdmin([]);
        $reminders = ApprovalReminderSettings::fromOptions();
        // The monitoring job's cutoff, from the same clock, so both agree on "waiting too long".
        $overdueApprovals = $reminders->enabled
            ? ($this->reviewQueue)()->countOverdueApprovals($this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'))
                ->modify('-' . $reminders->days . ' days')->format('Y-m-d H:i:s'))
            : 0;
        $usageDays = $this->getText('usage_days') === '90' ? 90 : 30;
        $cronHelp = AdminHelp::operator('keep-scheduled-jobs-running');
        $mailHelp = AdminHelp::operator('outbound-email-and-hourly-cap');
        ?>
        <div class="wrap">
            <h1>Parish Intake health</h1>
            <p>This page shows when intake was last checked and what needs attention. Times are in South African time.</p>
            <?php if ($this->alerts->isStalled()) : ?>
                <div class="notice notice-error"><p>Background jobs haven't run for more than 2 hours 15 minutes.
                    Check the cron job. <a href="<?php echo esc_url($cronHelp); ?>">What to do</a></p></div>
            <?php endif; ?>
            <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) : ?>
                <div class="notice notice-warning"><p>WordPress background jobs are disabled.
                    <a href="<?php echo esc_url($cronHelp); ?>">What to do</a></p></div>
            <?php endif; ?>
            <?php if (! $this->smtpPluginActive()) : ?>
                <div class="notice notice-warning"><p>No supported SMTP plugin is active. Email may use PHP mail without DKIM.
                    <a href="<?php echo esc_url($mailHelp); ?>">What to do</a></p></div>
            <?php endif; ?>
            <?php $this->renderCheckResults(); ?>
            <?php if (current_user_can(Capabilities::MANAGE_SETTINGS)) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>" />
                    <?php wp_nonce_field(self::ACTION); ?>
                    <button type="submit" class="button button-primary">Check now</button>
                </form>
                <p>Checks mailboxes, processes saved messages and sends queued email in three limited batches (up to 25 seconds each). It does not wait for the next cron run or for a mailbox's own interval, but a mailbox that just failed keeps its waiting time.</p>
            <?php endif; ?>
            <h2>Background jobs</h2>
            <p><a href="<?php echo esc_url($cronHelp); ?>">What to do if a job fails</a></p>
            <table class="widefat striped"><thead><tr><th>Job</th><th>Last run</th><th>Trigger</th><th>Last success</th><th>Failures in a row</th></tr></thead><tbody>
            <?php foreach ($this->scheduler->registeredJobs() as $job) :
                $state = $this->states->load($job->id()); ?>
                <tr><td><?php echo esc_html($job->label()); ?></td><td><?php echo esc_html(self::date($state->lastRunAt)); ?></td>
                <td><?php echo esc_html($state->lastTrigger ?? 'Not yet recorded'); ?></td>
                <td><?php echo esc_html(self::date($state->lastSuccessAt)); ?></td>
                <td><?php echo esc_html((string) $state->consecutiveFailures); ?></td></tr>
            <?php endforeach; ?></tbody></table>
            <h2>Waiting work</h2>
            <p>Inbound messages waiting to parse: <strong><?php echo esc_html((string) $queue['waiting']); ?></strong>;
                currently extracting: <?php echo esc_html((string) $queue['processing']); ?>;
                oldest waiting: <?php echo esc_html(self::date($queue['oldest_waiting'])); ?>;
                oldest extracting: <?php echo esc_html(self::date($queue['oldest_processing'])); ?>.
                <a href="<?php echo esc_url(admin_url('admin.php?page=adct-parish-intake-inbox')); ?>">View inbound messages</a></p>
            <p>Outbound email waiting: <strong><?php echo esc_html((string) $mail->pendingCount); ?></strong>;
                oldest waiting: <?php echo esc_html($mail->oldestPendingAgeSeconds === null ? 'None'
                    : intdiv($mail->oldestPendingAgeSeconds, 3600) . ' hours ' . intdiv($mail->oldestPendingAgeSeconds % 3600, 60) . ' minutes'); ?>;
                permanently failed: <?php echo esc_html((string) $mail->failedCount); ?>.
                <a href="<?php echo esc_url($mailHelp); ?>">What to do</a></p>
            <p>Events waiting for an approval decision for more than <?php echo esc_html((string) $reminders->days); ?> days:
                <strong><?php echo esc_html((string) $overdueApprovals); ?></strong>.
                <?php if ($reminders->enabled) : ?>
                    Approvers are reminded once per event; see <a href="<?php echo esc_url(admin_url('admin.php?page=adct-parish-intake-settings')); ?>">reminder settings</a>.
                <?php else : ?>
                    Reminders are switched off, so nobody is emailed about these.
                <?php endif; ?></p>
            <h2>Deaneries without an active approver</h2>
            <?php if ($deaneries === []) : ?><p>All active deaneries have an approver.</p>
            <?php else : ?><p>These deaneries need an approver; their items go to archdiocese reviewers:
                <?php echo esc_html(implode(', ', array_column($deaneries, 'name'))); ?>.
                <a href="<?php echo esc_url(admin_url('admin.php?page=adct-parish-intake-deaneries')); ?>">Set up approvers</a></p><?php endif; ?>
            <h2>Mailboxes</h2>
            <table class="widefat striped"><thead><tr><th>Mailbox</th><th>Last check</th><th>Last success</th><th>Last item</th><th>Failures in a row</th><th>Last error</th></tr></thead><tbody>
            <?php foreach ($this->mailboxes->findAllMailboxes() as $mailbox) :
                $health = $this->mailboxes->findHealth($mailbox->sourceId); ?>
                <tr><td><?php echo esc_html($mailbox->label); ?></td>
                <td><?php echo esc_html(self::date($health?->lastCheckedAt)); ?></td>
                <td><?php echo esc_html(self::date($health?->lastSuccessAt)); ?></td>
                <td><?php echo esc_html(self::date($health?->lastItemAt)); ?></td>
                <td><?php echo esc_html((string) ($health?->consecutiveFailures ?? 0)); ?></td>
                <td><?php echo esc_html(($health?->consecutiveFailures ?? 0) > 0 ? (string) $health?->lastError : ''); ?></td></tr>
            <?php endforeach; ?></tbody></table>
            <h2>Sources</h2>
            <p>Showing <?php echo esc_html((string) count($sources)); ?> of <?php echo esc_html((string) $sourceCount); ?> sources.
                <a href="<?php echo esc_url(admin_url('admin.php?page=adct-parish-intake-sources')); ?>">Manage sources and view errors</a></p>
            <table class="widefat striped"><thead><tr><th>Source</th><th>Status</th><th>Last check</th><th>Last success</th><th>Last item</th><th>Failures in a row</th><th>Last error</th></tr></thead><tbody>
            <?php foreach ($sources as $source) : ?>
                <tr><td><?php echo esc_html((string) ($source['parish_name'] ?? 'Archdiocese-wide') . ' — ' . (string) $source['type']); ?></td>
                <td><?php echo esc_html((string) $source['status']); ?></td>
                <td><?php echo esc_html(self::date($source['last_checked_at'])); ?></td>
                <td><?php echo esc_html(self::date($source['last_success_at'])); ?></td>
                <td><?php echo esc_html(self::date($source['last_item_at'])); ?></td>
                <td><?php echo esc_html((string) $source['consecutive_failures']); ?></td>
                <td><?php echo esc_html((int) $source['consecutive_failures'] > 0 ? (string) ($source['last_error'] ?? '') : ''); ?></td></tr>
            <?php endforeach; ?></tbody></table>
            <?php if ($page > 1) : ?><a href="<?php echo esc_url($this->pageUrl(['source_page' => $page - 1])); ?>">Previous sources</a><?php endif; ?>
            <?php if ($page * self::SOURCES_PER_PAGE < $sourceCount) : ?><a href="<?php echo esc_url($this->pageUrl(['source_page' => $page + 1])); ?>">Next sources</a><?php endif; ?>
            <?php if ($this->usage !== null) {
                echo self::usageSection(
                    $this->usage->report($usageDays),
                    $usageDays,
                    $this->pageUrl(['usage_days' => 30]) . '#ai-ocr-usage',
                    $this->pageUrl(['usage_days' => 90]) . '#ai-ocr-usage'
                ); // escaped inside
            } ?>
        </div>
        <?php
    }

    /**
     * ADR 0032: AI and OCR requests over the last 30 or 90 days, as totals per provider and model, then per day.
     *
     * @param list<array<string, mixed>> $rows from ProviderUsage::report()
     */
    public static function usageSection(array $rows, int $days, string $url30, string $url90): string
    {
        $columns = [
            ProviderUsage::CALLS => 'Requests', ProviderUsage::FAILURES => 'Failed', ProviderUsage::TIMEOUTS => 'Timed out',
            ProviderUsage::RATE_LIMITED => 'Provider rate limit', ProviderUsage::CAP_HITS => 'Daily limit reached',
            ProviderUsage::COOLDOWN_SKIPS => 'Skipped while cooling down',
        ];
        $table = static function (array $rows, bool $byDay) use ($columns): string {
            $html = '<table class="widefat striped"><thead><tr>' . ($byDay ? '<th>Day (UTC)</th>' : '')
                . '<th>Service</th><th>Provider</th><th>Model</th>';
            foreach ($columns as $label) {
                $html .= '<th>' . esc_html($label) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>' . ($byDay ? '<td>' . esc_html((string) $row['usage_date']) . '</td>' : '')
                    . '<td>' . esc_html(strtoupper((string) $row['service'])) . '</td>'
                    . '<td>' . esc_html((string) $row['provider'] ?: '—') . '</td>'
                    . '<td>' . esc_html((string) $row['model'] ?: '—') . '</td>';
                foreach (array_keys($columns) as $counter) {
                    $html .= '<td>' . esc_html((string) (int) $row[$counter]) . '</td>';
                }
                $html .= '</tr>';
            }

            return $html . '</tbody></table>';
        };
        $html = '<h2 id="ai-ocr-usage">AI and OCR usage</h2><p>Requests sent to the AI and OCR providers in the last '
            . esc_html((string) $days) . ' days. Days are UTC days, the same days the daily limits count. Show: '
            . ($days === 30 ? '<strong>30 days</strong>' : '<a href="' . esc_url($url30) . '">30 days</a>') . ' | '
            . ($days === 90 ? '<strong>90 days</strong>' : '<a href="' . esc_url($url90) . '">90 days</a>') . '</p>';
        if ($rows === []) {
            return $html . '<p>No AI or OCR requests in this period.</p>';
        }

        return $html . '<h3>Totals</h3>' . $table(ProviderUsage::totals($rows), false) . '<h3>By day</h3>' . $table($rows, true);
    }

    /** The outcome of the three Check now runs, read back from the redirect. */
    private function renderCheckResults(): void
    {
        $results = explode(',', sanitize_text_field($this->getText('checked')));
        $labels = [];
        foreach (['Mailbox job', 'Saved-message parsing', 'Outbound email'] as $index => $label) {
            $status = JobRunStatus::tryFrom($results[$index] ?? '');
            if ($status !== null) {
                $labels[] = $label . ': ' . str_replace('_', ' ', $status->value);
            }
        }
        $report = MailboxCheckReport::fromQuery($this->getText('mailboxes'));
        $mailboxes = match (true) {
            $report !== null => $report->sentence(),
            ($results[0] ?? '') === JobRunStatus::LOCKED->value => 'No mailbox was checked: another run is already in progress.',
            default => '',
        };
        $class = in_array('failed', $results, true) ? 'notice-error' : ($report?->isClean() ? 'notice-info' : 'notice-warning');
        if (count($labels) === 3) : ?>
            <div class="notice <?php echo esc_attr($class); ?>">
                <p>Check now results: <?php echo esc_html(implode('; ', $labels)); ?>. Review the jobs and queues below.</p>
                <?php if ($mailboxes !== '') : ?><p><?php echo esc_html($mailboxes); ?></p><?php endif; ?>
            </div>
        <?php endif;
    }

    private function smtpPluginActive(): bool
    {
        foreach (['fluent-smtp/fluent-smtp.php', 'wp-mail-smtp/wp_mail_smtp.php', 'post-smtp/postman-smtp.php'] as $plugin) {
            if (is_plugin_active($plugin) || (function_exists('is_plugin_active_for_network') && is_plugin_active_for_network($plugin))) {
                return true;
            }
        }
        return false;
    }

    private static function date(DateTimeImmutable|string|null $value): string
    {
        if ($value === null || $value === '') {
            return 'Not yet recorded';
        }
        $date = is_string($value) ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : $value;
        return $date->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('d/m/Y H:i');
    }
}
