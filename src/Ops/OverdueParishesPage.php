<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Directory\CsvFormulaGuard;
use ADCT\ParishIntake\Core\Directory\ParishCadence;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Directory\FollowUpRepository;
use ADCT\ParishIntake\Directory\ParishReminderSettings;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * ADR 0030: parishes not heard from within their cadence (sortable, CSV), and each parish's follow-up log with
 * a form to record a call, visit or email and its outcome. The parish screen shows the log as its Follow-ups tab.
 */
final class OverdueParishesPage extends AdminScreen
{
    public const PAGE_SLUG = 'adct-parish-intake-overdue';
    protected const CAPABILITY = Capabilities::MANAGE_DIRECTORY;
    protected const DENIED = 'You do not have permission to follow up parishes.';
    private const HEADERS = [
        'name' => 'Parish', 'deanery' => 'Deanery', 'cadence' => 'Cadence (days)', 'last_received' => 'Last heard from',
        'days_overdue' => 'Days overdue', 'reminders' => 'Reminders', 'last_reminder' => 'Last reminder',
        'last_follow_up' => 'Latest follow-up', 'outcome' => 'Outcome',
    ];

    /** @var callable(): ParishReminderSettings */
    private $settingsProvider;

    public function __construct(
        private readonly ParishRepository $parishes,
        private readonly FollowUpRepository $followUps,
        private readonly AuditLogRepository $audit,
        private readonly ActorResolver $actor,
        private readonly ClockInterface $clock,
        callable $settingsProvider
    ) {
        $this->settingsProvider = $settingsProvider;
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Overdue parishes', 'Overdue parishes', self::CAPABILITY, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        $settings = $this->settings();
        [$sort, $descending] = $this->sorting();
        $rows = ParishCadence::sort($this->report($settings), $sort, $descending);
        $export = wp_nonce_url(add_query_arg(['action' => 'adct_pi_overdue_export', 'orderby' => $sort, 'order' => $descending ? 'desc' : 'asc'], admin_url('admin-post.php')), 'adct_pi_overdue_export');
        ?>
        <div class="wrap">
            <h1>Overdue parishes</h1>
            <p>Parishes we have not heard from, by email or My events, within their expected cadence. A parish with no cadence of its own uses <?php echo esc_html((string) $settings->defaultCadenceDays); ?> days; a cadence of 0 means it is not monitored. A parish never heard from counts from when it was added.</p>
            <?php if (! $settings->enabled) : ?>
                <div class="notice notice-info inline"><p>Reminder emails to overdue parishes are switched off under <strong>Parish Intake → Settings → Parish reminders</strong>. This report still lists them.</p></div>
            <?php endif; ?>
            <p><a class="button" href="<?php echo esc_url($export); ?>">Export CSV</a></p>
            <table class="widefat striped">
                <thead><tr>
                    <?php foreach (self::HEADERS as $key => $label) : ?>
                        <th scope="col"><?php
                        if (in_array($key, ParishCadence::SORTS, true)) {
                            $next = $key === $sort && ! $descending ? 'desc' : 'asc';
                            echo '<a href="' . esc_url($this->pageUrl(['orderby' => $key, 'order' => $next])) . '">' . esc_html($label)
                                . ($key === $sort ? ($descending ? ' &darr;' : ' &uarr;') : '') . '</a>';
                        } else {
                            echo esc_html($label);
                        }
                        ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="<?php echo esc_attr((string) count(self::HEADERS)); ?>">No parish is overdue.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row) : ?>
                        <?php $cells = self::cells($row, $settings); ?>
                        <tr>
                            <td><a href="<?php echo esc_url(self::parishUrl((int) $row['id'])); ?>"><?php echo esc_html($cells[0]); ?></a></td>
                            <?php foreach (array_slice($cells, 1) as $cell) : ?>
                                <td><?php echo esc_html($cell); ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function handleExport(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_overdue_export');
        [$sort, $descending] = $this->sorting();
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="overdue-parishes.csv"');
        header('X-Content-Type-Options: nosniff');
        $stream = fopen('php://output', 'wb');
        if (! is_resource($stream)) {
            wp_die(esc_html__('The CSV export could not be started.', 'adct-parish-intake'), '', ['response' => 500]);
        }
        foreach ($this->exportLines($sort, $descending) as $line) {
            fputcsv($stream, $line, ',', '"', '');
        }
        fclose($stream);
        exit;
    }

    /**
     * The export: the header row, then the overdue parishes in the screen's order, every cell formula-guarded.
     *
     * @return list<list<string>>
     */
    public function exportLines(string $sort, bool $descending): array
    {
        $settings = $this->settings();
        $lines = [array_values(self::HEADERS)];
        foreach (ParishCadence::sort($this->report($settings), $sort, $descending) as $row) {
            $lines[] = self::cells($row, $settings);
        }

        return array_map(static fn (array $line): array => array_map(static fn (string $cell): string => CsvFormulaGuard::protect($cell), $line), $lines);
    }

    /** Records a manual follow-up from the parish's Follow-ups tab; the parish is re-read, never trusted. */
    public function handleRecordFollowUp(): void
    {
        $this->requireCapability();
        $parishId = absint($this->postText('parish_id'));
        check_admin_referer('adct_pi_parish_follow_up_' . $parishId);
        if ($this->parishes->findById($parishId) === null) {
            wp_die(esc_html__('The parish could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
        }
        $channel = sanitize_key($this->postText('channel'));
        $outcome = sanitize_key($this->postText('outcome'));
        if (! isset(FollowUpRepository::CHANNELS[$channel], FollowUpRepository::OUTCOMES[$outcome])) {
            wp_die(esc_html__('Choose how you followed up and what came of it.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        $note = mb_substr(sanitize_textarea_field($this->postText('note')), 0, 1000);
        $this->followUps->record($parishId, FollowUpRepository::KIND_MANUAL, $channel, $note === '' ? null : $note, null, $outcome);
        try {
            $this->audit->write($this->actor->actor(), AuditAction::FOLLOW_UP_RECORDED, AuditSubjectType::PARISH, $parishId, [
                'channel' => $channel, 'outcome' => $outcome,
            ]);
        } catch (RuntimeException $failure) {
            error_log('[ADCT Parish Intake] The follow-up audit row could not be written (' . $failure->getMessage() . ').');
        }
        wp_safe_redirect(add_query_arg(['follow_up_saved' => 1], self::parishUrl($parishId)));
        exit;
    }

    /** The parish screen's Follow-ups tab: where the parish stands, its log, and the form. */
    public function renderParishTab(int $parishId): void
    {
        $settings = $this->settings();
        $parish = $this->parishes->findById($parishId);
        if (isset($_GET['follow_up_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Follow-up recorded.</p></div>';
        }
        if ($parish === null || ($parish['status'] ?? '') !== 'active') {
            echo '<p>This parish is inactive, so it is not monitored.</p>';
        } else {
            $days = ParishCadence::days($parish['expected_cadence_days'] ?? null, $settings->defaultCadenceDays);
            $last = (string) ($parish['last_received_at'] ?? '');
            $status = $days === null ? 'Not monitored (cadence 0).' : 'Expected every ' . $days . ' days. ';
            if ($days !== null) {
                $late = ParishCadence::daysOverdue(ParishCadence::dueAt($last === '' ? null : $last, (string) $parish['created_at'], $days), $this->clock->now());
                $status .= $late >= 0 ? 'Overdue by ' . $late . ' day(s).' : 'Not due for ' . (-$late) . ' day(s).';
            }
            echo '<p><strong>Last heard from:</strong> ' . esc_html($last === '' ? 'never' : self::local($last)) . '. ' . esc_html($status) . '</p>';
        }
        $log = $this->followUps->forParish($parishId);
        ?>
        <table class="widefat striped">
            <thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">How</th><th scope="col">Outcome</th><th scope="col">Note</th></tr></thead>
            <tbody>
                <?php if ($log === []) : ?>
                    <tr><td colspan="5">No follow-ups yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($log as $entry) : ?>
                    <tr>
                        <td><?php echo esc_html(self::local((string) ($entry['sent_at'] ?? ''))); ?></td>
                        <td><?php echo esc_html(FollowUpRepository::label((string) $entry['kind'])); ?></td>
                        <td><?php echo esc_html(FollowUpRepository::label((string) $entry['channel'])); ?></td>
                        <td><?php echo esc_html(FollowUpRepository::label((string) ($entry['outcome'] ?? ''))); ?></td>
                        <td><?php echo esc_html((string) ($entry['note'] ?? '')); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <h2>Record a follow-up</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="adct_pi_parish_follow_up" />
            <input type="hidden" name="parish_id" value="<?php echo esc_attr((string) $parishId); ?>" />
            <?php wp_nonce_field('adct_pi_parish_follow_up_' . $parishId); ?>
            <p><label for="follow-up-channel">How</label><br /><?php self::select('follow-up-channel', 'channel', FollowUpRepository::CHANNELS); ?></p>
            <p><label for="follow-up-outcome">Outcome</label><br /><?php self::select('follow-up-outcome', 'outcome', FollowUpRepository::OUTCOMES); ?></p>
            <p><label for="follow-up-note">Note (staff only)</label><br /><textarea id="follow-up-note" class="large-text" rows="3" maxlength="1000" name="note"></textarea></p>
            <?php submit_button('Record follow-up', 'secondary'); ?>
        </form>
        <?php
    }

    /**
     * Overdue parishes with their reminder and follow-up summary.
     *
     * @return list<array<string, mixed>>
     */
    private function report(ParishReminderSettings $settings): array
    {
        $summary = $this->followUps->summaryByParish();
        $rows = [];
        foreach (ParishCadence::overdue($this->parishes->findForMonitoring(), $this->clock->now(), $settings->defaultCadenceDays) as $row) {
            $id = (int) $row['id'];
            $latest = $summary[$id]['latest'] ?? null;
            $rows[] = [
                'last_reminder_at' => $summary[$id]['last_reminder_at'] ?? null,
                'last_follow_up_at' => $latest['sent_at'] ?? null,
                'latest' => $latest,
            ] + $row;
        }

        return $rows;
    }

    /**
     * One report row as text, in HEADERS order; the screen escapes it and the export guards it.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function cells(array $row, ParishReminderSettings $settings): array
    {
        $latest = is_array($row['latest'] ?? null) ? $row['latest'] : null;
        $reminders = (int) ($row['reminders_enabled'] ?? 0) !== 1 ? 'Off for this parish'
            : ((int) ($row['reminder_contacts'] ?? 0) === 0 ? 'Nobody opted in'
            : ($settings->enabled ? 'On' : 'Off (site-wide)'));
        $lastReminder = (string) ($row['last_reminder_at'] ?? '');
        $last = (string) ($row['last_received_at'] ?? '');

        return [
            (string) $row['name'],
            (string) ($row['deanery_name'] ?? ''),
            (string) $row['cadence_days'],
            $last === '' ? 'Never' : self::local($last),
            (string) $row['days_overdue'],
            $reminders,
            $lastReminder === '' ? '' : self::local($lastReminder),
            $latest === null ? '' : self::local((string) $latest['sent_at']) . ' ' . FollowUpRepository::label((string) $latest['kind'])
                . ' (' . FollowUpRepository::label((string) $latest['channel']) . ')',
            $latest === null ? '' : FollowUpRepository::label((string) ($latest['outcome'] ?? '')),
        ];
    }

    /** @return array{0: string, 1: bool} */
    private function sorting(): array
    {
        $sort = sanitize_key($this->getText('orderby'));
        $sort = in_array($sort, ParishCadence::SORTS, true) ? $sort : 'days_overdue';
        $order = sanitize_key($this->getText('order'));

        return [$sort, $order === '' ? $sort === 'days_overdue' : $order === 'desc'];
    }

    private function settings(): ParishReminderSettings
    {
        $settings = ($this->settingsProvider)();
        if (! $settings instanceof ParishReminderSettings) {
            throw new RuntimeException('The parish reminder settings provider returned an invalid value.');
        }

        return $settings;
    }

    private static function parishUrl(int $parishId): string
    {
        return add_query_arg(['page' => 'adct-parish-intake-parishes', 'action' => 'edit', 'id' => $parishId, 'tab' => 'follow_ups'], admin_url('admin.php'));
    }

    /** A stored UTC time as a Johannesburg date and time. */
    private static function local(string $utc): string
    {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new DateTimeZone('UTC'));

        return $time === false ? '' : $time->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('Y-m-d H:i');
    }

    /** @param array<string, string> $options */
    private static function select(string $id, string $name, array $options): void
    {
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" required>';
        foreach ($options as $value => $label) {
            echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
        }
        echo '</select>';
    }
}
