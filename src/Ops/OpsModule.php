<?php

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Context;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Infra\Database\SchemaInstaller;
use ADCT\ParishIntake\Module;
use ADCT\ParishIntake\Review\Login\LoginHandler;
use ADCT\ParishIntake\Review\ReviewQueuePage;

/** The Parish Intake menu, settings, health, roles and the portal-role limits on wp-admin. */
final class OpsModule extends Module
{
    /** ADR 0007/0028: a parish contact's session. Overridable with `ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS`. */
    public const DEFAULT_AUTH_COOKIE_LIFETIME_DAYS = 365;
    /** ADR 0028: a deanery approver can publish, so a shorter session. Overridable with `ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS`. */
    public const DEFAULT_APPROVER_COOKIE_LIFETIME_DAYS = 30;

    private Context $context;

    public function register(Context $c): void
    {
        $this->context = $c;
        $parser = $c->parserPage(...);
        $outbound = $c->outboundMailPage(...);
        $jobs = $c->scheduledJobsPage(...);

        self::hook('admin_init', $parser, 'maybeHandleSettings');
        self::hook('admin_enqueue_scripts', $parser, 'enqueueOcrAssets');
        // Registration order is the order of the Parish Intake submenu, so every feature's screen is listed here.
        foreach ([
            $parser,
            $c->deaneriesPage(...),
            $c->parishesPage(...),
            $c->overdueParishesPage(...),
            $c->sendersPage(...),
            $c->sourcesPage(...),
            $c->mailboxesPage(...),
            $c->inboundMessagesPage(...),
            $c->reviewQueuePage(...),
            $outbound,
            $jobs,
            $c->healthPage(...),
            $c->auditLogPage(...),
        ] as $page) {
            self::hook('admin_menu', $page, 'registerMenu');
        }

        add_filter('show_admin_bar', [$this, 'hideAdminBarForPortalRoles']);
        add_filter('auth_cookie_expiration', [$this, 'authCookieExpiration'], 10, 3);
        add_filter('wp_pre_insert_user_data', [$this, 'keepPortalAccountEmail'], 10, 4);
        $c->adminHelp()->register();
        self::hook('admin_post_adct_pi_health_check_now', $c->healthPage(...), 'handleCheckNow');
        add_action('init', [$this, 'checkHealthAlerts'], 20);
        add_action('admin_init', [$this, 'maybeUpgradeRoles'], 1);
        add_action('admin_init', [$this, 'restrictWpAdminForPortalRoles'], 2);
        self::hook('admin_init', $outbound, 'maybeHandleSettings');
        self::hook('admin_post_adct_pi_run_job', $jobs, 'handleRunNow');
        self::hook('admin_post_adct_pi_overdue_export', $c->overdueParishesPage(...), 'handleExport');
        self::hook('admin_post_adct_pi_parish_follow_up', $c->overdueParishesPage(...), 'handleRecordFollowUp');
        add_action('admin_notices', [$this, 'renderMigrationNotice']);
        self::hook('admin_notices', $outbound, 'renderAdminNotice');
        self::hook('admin_notices', $jobs, 'renderResultNotice');
    }

    public function maybeUpgradeRoles(): void
    {
        $this->context->roleInstaller()->upgradeIfNeeded();
    }

    public function checkHealthAlerts(): void
    {
        if (get_transient('adct_pi_health_scan') !== false) {
            return;
        }
        try {
            $this->context->healthAlerts()->check();
            set_transient('adct_pi_health_scan', '1', 300);
        } catch (\Throwable $failure) {
            error_log('[ADCT Parish Intake] Health alert check failed (' . get_class($failure) . '): '
                . $failure->getMessage());
        }
    }

    public function restrictWpAdminForPortalRoles(): void
    {
        $self = $_SERVER['PHP_SELF'] ?? null;
        if (! is_admin() || (defined('DOING_AJAX') && DOING_AJAX) || (is_string($self) && basename($self) === 'admin-post.php')) {
            return;
        }

        $user = wp_get_current_user();
        if (! ($user instanceof \WP_User) || (int) $user->ID === 0 || ! self::portalOnly($user)) {
            return;
        }

        // Deans may still open the wp-admin review queue.
        if (current_user_can(Capabilities::APPROVE_DEANERY)
            && isset($_GET['page']) && is_string($_GET['page'])
            && wp_unslash($_GET['page']) === ReviewQueuePage::PAGE_SLUG) {
            return;
        }

        wp_safe_redirect(home_url('/'));
        exit;
    }

    /**
     * ADR 0028: a portal-only account can not change its own email by any route (REST, profile.php, wp_update_user).
     * The address is how staff and the contact directory know the account, so it is changed only by someone else,
     * such as an administrator editing the account. Every other field of the profile still saves.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function keepPortalAccountEmail(array $data, bool $update, int|null $userId = null, array $userdata = []): array
    {
        if (! $update || $userId === null || $userId < 1 || get_current_user_id() !== $userId) {
            return $data;
        }
        $stored = get_userdata($userId);
        if ($stored instanceof \WP_User && LoginHandler::portalOnly($stored) && isset($data['user_email'])) {
            $data['user_email'] = (string) $stored->user_email;
        }

        return $data;
    }

    public function hideAdminBarForPortalRoles(bool $show): bool
    {
        $user = wp_get_current_user();

        return $user instanceof \WP_User && self::portalOnly($user) ? false : $show;
    }

    public function renderMigrationNotice(): void
    {
        if (! function_exists('current_user_can') || ! current_user_can(Capabilities::MANAGE_SETTINGS)) {
            return;
        }

        $message = get_option(SchemaInstaller::ERROR_OPTION, '');
        if (is_string($message) && $message !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        }
    }

    /**
     * ADR 0007/0028: only portal-only accounts (LoginHandler::portalOnly) get a long cookie, so staff, even one who
     * also holds a portal role, keep WordPress's own expiry. A deanery approver (also one who is a parish contact)
     * gets the shorter approver lifetime. An absurd constant falls back.
     */
    public function authCookieExpiration(int $expiration, int $userId, bool $remember = false): int
    {
        $user = get_userdata($userId);
        if (! $user instanceof \WP_User || ! LoginHandler::portalOnly($user)) {
            return $expiration;
        }
        $approver = in_array('deanery_approver', $user->roles, true);

        return self::lifetimeDays(
            $approver ? 'ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS' : 'ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS',
            $approver ? self::DEFAULT_APPROVER_COOKIE_LIFETIME_DAYS : self::DEFAULT_AUTH_COOKIE_LIFETIME_DAYS
        ) * DAY_IN_SECONDS;
    }

    private static function lifetimeDays(string $constant, int $default): int
    {
        $days = defined($constant) ? constant($constant) : $default;
        if (! is_numeric($days) || (int) $days < 1) {
            error_log('[ADCT Parish Intake] Ignoring ' . $constant . '; using the default of ' . $default . ' days.');

            return $default;
        }

        return (int) $days;
    }

    /** A portal role (parish contact or dean) without staff editing rights. */
    private static function portalOnly(\WP_User $user): bool
    {
        return self::hasPortalRole($user) && ! current_user_can('edit_posts');
    }

    private static function hasPortalRole(\WP_User $user): bool
    {
        return in_array('parish_contact', $user->roles, true)
            || in_array('deanery_approver', $user->roles, true);
    }
}
