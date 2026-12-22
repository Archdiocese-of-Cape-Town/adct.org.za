<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditEntry;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditQuery;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The read-only audit log screen: a GET filter form, no write action and no nonce. The window defaults to three
 * months and never reaches past the 24-month retention horizon, and pages are 25 rows, so one request stays bounded.
 */
final class AuditLogPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-audit-log';
    protected const CAPABILITY = Capabilities::VIEW_REPORTS;
    protected const DENIED = 'You do not have permission to view the audit log.';
    private const PAGE_SIZE = 25;
    private const DEFAULT_WINDOW_MONTHS = 3;
    private const WINDOW_CHOICES = [1, 3, 6, 12, 24];

    public function __construct(
        private AuditLogRepository $audit,
        private ClockInterface $clock,
        private DateTimeZone $timezone
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Audit log', 'Audit log', Capabilities::VIEW_REPORTS, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function renderPage(): void
    {
        $this->requireCapability();

        $zone = self::siteZone($this->timezone);
        $filters = $this->filters(self::now($this->clock, $zone));
        $query = new AuditQuery($filters['action'], $filters['subjectType'], $filters['subjectId'], $filters['actor'], $filters['since'], null);
        [$entries, $total, $page, $totalPages] = [[], 0, 1, 1];

        try {
            $total = $this->audit->count($query);
            $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
            $page = min($this->queryPage(), $totalPages);
            $entries = $this->audit->entries($query->withPaging(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
        } catch (Throwable $failure) {
            // Validated filters, so this is the database: say so instead of rendering "nothing happened".
            error_log('[ADCT Parish Intake] The audit log could not be read (' . get_class($failure) . ').');
            [$entries, $total, $page, $totalPages] = [[], 0, 1, 1];
        }
        ?>
        <div class="wrap">
            <h1>Audit log</h1>
            <hr class="wp-header-end" />
            <p>
                Every approval, refusal, edit, assignment, publication, trust change and revert, with who did it and when.
                Entries are added, never changed or removed, and are cleared only by the retention schedule on the
                <a href="<?php echo esc_url($this->pageUrl(['window' => AuditQuery::MAXIMUM_WINDOW_MONTHS])); ?>">Scheduled jobs</a>
                screen after <?php echo esc_html((string) AuditQuery::MAXIMUM_WINDOW_MONTHS); ?> months.
            </p>
            <?php if ($filters['invalid']) : ?>
                <div class="notice notice-warning"><p>Part of that filter was not recognised, so it was ignored. Showing the recent entries instead.</p></div>
            <?php endif; ?>
            <?php $this->renderFilters($filters); ?>
            <table class="widefat striped">
                <thead><tr><th scope="col">When</th><th scope="col">Actor</th><th scope="col">Action</th><th scope="col">Subject</th><th scope="col">Details</th></tr></thead>
                <tbody>
                    <?php if ($entries === []) : ?>
                        <tr><td colspan="5">No audit entries match this filter.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($entries as $entry) : ?>
                        <tr>
                            <td><?php echo esc_html(self::time($entry->createdAt, $zone)); ?></td>
                            <td><?php echo esc_html($entry->actor); ?></td>
                            <td><?php echo esc_html($entry->actionLabel()); ?></td>
                            <td><?php echo esc_html($entry->subjectLabelWithId()); ?></td>
                            <td><?php echo esc_html(self::details($entry)); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            $this->renderPrevNext(
                ['action' => $filters['action'], 'subject_type' => $filters['subjectType'], 'actor' => $filters['actor'], 'window' => (string) $filters['window']]
                    + ($filters['subjectId'] > 0 ? ['subject_id' => (string) $filters['subjectId']] : []),
                $page,
                $totalPages,
                sprintf('%d entries', $total)
            );
            ?>
        </div>
        <?php
    }

    /** The site's zone (wp_timezone(), which may differ from the plugin's), else $fallback. */
    public static function siteZone(DateTimeZone $fallback): DateTimeZone
    {
        $zone = function_exists('wp_timezone') ? wp_timezone() : null;

        return $zone instanceof DateTimeZone ? $zone : $fallback;
    }

    public static function now(ClockInterface $clock, DateTimeZone $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $clock->now()->getTimestamp()))->setTimezone($zone);
    }

    /** A row's moment, day first, in $zone. */
    public static function time(DateTimeImmutable $moment, DateTimeZone $zone): string
    {
        return $moment->setTimezone($zone)->format('d/m/Y H:i');
    }

    /** The details column as one line of plain text for the caller to escape; non-JSON is shown raw. */
    public static function details(AuditEntry $entry): string
    {
        if ($entry->details === null || trim($entry->details) === '') {
            return '—';
        }

        $decoded = $entry->decoded();

        if ($decoded === null) {
            return $entry->details;
        }

        $parts = [];

        if (is_array($decoded['changed'] ?? null)) {
            foreach ($decoded['changed'] as $change) {
                $text = static fn (string $key): string => is_array($change) && is_scalar($change[$key] ?? null) ? (string) $change[$key] : '';

                if ($text('option') !== '') {
                    $parts[] = sprintf('%s: %s → %s', $text('option'), $text('before'), $text('after'));
                }
            }

            return $parts === [] ? '—' : implode('; ', $parts);
        }

        foreach ($decoded as $key => $value) {
            $parts[] = $key . ': ' . match (true) {
                $value === null => 'none',
                is_bool($value) => $value ? 'yes' : 'no',
                is_scalar($value) => (string) $value,
                is_array($value) => sprintf('%d item(s)', count($value)),
                default => 'value',
            };
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }

    /**
     * The filters, validated; anything unrecognised is dropped and flagged rather than refused.
     *
     * @return array{action: string, subjectType: string, subjectId: int, actor: string, window: int, since: DateTimeImmutable, invalid: bool}
     */
    private function filters(DateTimeImmutable $now): array
    {
        $action = $this->getText('action');
        $subjectType = $this->getText('subject_type');
        $subjectIdText = $this->getText('subject_id');
        $windowText = $this->getText('window');
        $window = $windowText === '' ? self::DEFAULT_WINDOW_MONTHS : absint($windowText);
        $invalid = ($action !== '' && ! in_array($action, AuditAction::values(), true))
            || ($subjectType !== '' && ! in_array($subjectType, AuditSubjectType::values(), true))
            || ($subjectIdText !== '' && preg_match('/\A\d{1,18}\z/', $subjectIdText) !== 1);

        if ($window < 1 || $window > AuditQuery::MAXIMUM_WINDOW_MONTHS) {
            $window = self::DEFAULT_WINDOW_MONTHS;
            $invalid = $windowText !== '';
        }

        return [
            'action' => in_array($action, AuditAction::values(), true) ? $action : '',
            'subjectType' => in_array($subjectType, AuditSubjectType::values(), true) ? $subjectType : '',
            'subjectId' => preg_match('/\A\d{1,18}\z/', $subjectIdText) === 1 ? (int) $subjectIdText : 0,
            'actor' => sanitize_text_field($this->getText('actor')),
            'window' => $window,
            'since' => $now->modify(sprintf('-%d months', $window)),
            'invalid' => $invalid,
        ];
    }

    /** @param array{action: string, subjectType: string, subjectId: int, actor: string, window: int} $filters */
    private function renderFilters(array $filters): void
    {
        ?>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
            <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>" />
            <p class="search-box">
                <label class="screen-reader-text" for="adct-pi-audit-actor">Filter by actor</label>
                <input type="search" id="adct-pi-audit-actor" name="actor" value="<?php echo esc_attr($filters['actor']); ?>" placeholder="Actor email address" />
            </p>
            <div class="tablenav top">
                <div class="alignleft actions">
                    <label class="screen-reader-text" for="adct-pi-audit-action">Filter by action</label>
                    <select id="adct-pi-audit-action" name="action">
                        <option value="">All actions</option>
                        <?php foreach (AuditAction::labels() as $value => $label) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($filters['action'], $value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="screen-reader-text" for="adct-pi-audit-subject-type">Filter by subject type</label>
                    <select id="adct-pi-audit-subject-type" name="subject_type">
                        <option value="">All subjects</option>
                        <?php foreach (AuditSubjectType::labels() as $value => $label) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($filters['subjectType'], $value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="screen-reader-text" for="adct-pi-audit-subject-id">Filter by subject ID</label>
                    <input type="number" min="0" step="1" size="6" id="adct-pi-audit-subject-id" name="subject_id" value="<?php echo $filters['subjectId'] > 0 ? esc_attr((string) $filters['subjectId']) : ''; ?>" />
                    <label class="screen-reader-text" for="adct-pi-audit-window">Filter by period</label>
                    <select id="adct-pi-audit-window" name="window">
                        <?php foreach (self::WINDOW_CHOICES as $choice) : ?>
                            <option value="<?php echo esc_attr((string) $choice); ?>" <?php selected($filters['window'], $choice); ?>><?php echo esc_html(sprintf('Last %d month(s)', $choice)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="button">Filter</button>
                </div>
                <br class="clear" />
            </div>
        </form>
        <?php
    }
}
