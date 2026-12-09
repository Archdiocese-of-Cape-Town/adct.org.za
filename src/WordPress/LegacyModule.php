<?php

namespace ADCT\ParishIntake\WordPress;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Infra\Settings\Secrets;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\Review\FrontEndApprovalQueue;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use ADCT\ParishIntake\Review\ReviewQueuePage;
use ADCT\ParishIntake\WordPress\Database\SchemaInstaller;
use Closure;

/**
 * Every hook the plugin registers, grouped by the feature module it will move
 * to. Services are built when their hook first fires, not at boot.
 *
 * Group order matters only where two features share a hook and priority:
 * admin_notices (Publish, then Ops), admin_enqueue_scripts (Review, then
 * Intake), admin_init (Intake, then Ops) and init 10 (Public, then the
 * scheduler). admin_menu stays in one method because call order is the
 * submenu order.
 */
final class LegacyModule implements Module
{
    /**
     * ADR 0007: a magic-link sign-in gets a long session for the two portal
     * roles. Overridable with `ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS`.
     */
    public const DEFAULT_AUTH_COOKIE_LIFETIME_DAYS = 365;

    private Context $context;

    public function register(Context $context): void
    {
        $this->context = $context;

        if (! function_exists('add_action')) {
            return;
        }

        $this->confirm();
        $this->public();
        $this->publish();
        $this->review();
        $this->intake();
        $this->directory();
        $this->adminMenus();
        $this->ops();
    }

    /** A hook whose service is resolved from the Context when it fires. */
    private function hook(string $hook, Closure $service, string $method, int $priority = 10, int $args = 1): void
    {
        add_action($hook, static fn (mixed ...$a): mixed => $service()->{$method}(...$a), $priority, $args);
    }

    private function confirm(): void
    {
        $endpoint = $this->context->actionTokenEndpoint(...);
        $this->hook('query_vars', $endpoint, 'registerQueryVars');
        $this->hook('template_redirect', $endpoint, 'handleRequest', 0);
    }

    private function public(): void
    {
        $c = $this->context;
        $listing = $c->publicEventListing(...);
        $this->hook('template_redirect', $c->publicIcsFeed(...), 'handleRequest', 1);
        $this->hook('init', $c->publicEventPage(...), 'register', 12);
        $this->hook('init', $listing, 'register', 10);
        $this->hook('rest_api_init', $listing, 'registerRestRoute');
        $this->hook('wp_enqueue_scripts', $listing, 'styles');
        $this->hook('save_post_adct_event', $listing, 'invalidate', 30);
        $this->hook('rest_after_insert_adct_event', $listing, 'invalidateTerms', 30);
        $this->hook('transition_post_status', $listing, 'invalidateOnStatus', 30, 3);
        $this->hook('before_delete_post', $listing, 'invalidate', 30);
        $this->hook('added_post_meta', $listing, 'invalidateMeta', 10, 2);
        $this->hook('updated_post_meta', $listing, 'invalidateMeta', 10, 2);
        $this->hook('deleted_post_meta', $listing, 'invalidateMeta', 10, 2);
        $this->hook('set_object_terms', $listing, 'invalidateTerms', 10, 1);
    }

    private function publish(): void
    {
        $c = $this->context;
        $postType = $c->eventPostType(...);
        $editor = $c->eventEditor(...);
        $occurrences = $c->eventOccurrenceHooks(...);
        $keywords = $c->eventTypeKeywords(...);

        $this->hook('init', $postType, 'register', 5);
        $this->hook(EventPostType::TAXONOMY . '_add_form_fields', $keywords, 'renderAddField');
        $this->hook(EventPostType::TAXONOMY . '_edit_form_fields', $keywords, 'renderEditField');
        $this->hook('created_' . EventPostType::TAXONOMY, $keywords, 'save');
        $this->hook('edited_' . EventPostType::TAXONOMY, $keywords, 'save');
        $this->hook('add_meta_boxes_adct_event', $editor, 'registerMetaBox');
        $this->hook('add_meta_boxes_' . EventPostType::POST_TYPE, $c->changeHistoryBox(...), 'register');
        $this->hook('save_post_adct_event', $editor, 'handleSavePost', 10, 3);
        $this->hook('save_post_adct_event', $occurrences, 'handleSavePost', 20, 3);
        $this->hook('rest_after_insert_adct_event', $occurrences, 'handleRestAfterInsert', 10, 3);
        $this->hook('transition_post_status', $occurrences, 'handleStatusTransition', 10, 3);
        $this->hook('before_delete_post', $occurrences, 'handleBeforeDeletePost', 10, 2);
        $this->hook('rest_request_before_callbacks', $occurrences, 'beginRestWrite', 10, 3);
        $this->hook('rest_request_after_callbacks', $occurrences, 'endRestWrite', 10, 3);
        $this->hook('rest_post_dispatch', $occurrences, 'filterRestResponse', 10, 3);
        $this->hook('admin_notices', $postType, 'renderSetupNotice');
        $this->hook('admin_notices', $editor, 'renderValidationNotice');
        $this->hook('admin_notices', $occurrences, 'renderFailureNotice');
        $this->hook('manage_adct_event_posts_columns', $editor, 'filterColumns');
        $this->hook('manage_adct_event_posts_custom_column', $editor, 'renderColumn', 10, 2);
        $this->hook('restrict_manage_posts', $editor, 'renderListFilters');
        $this->hook('pre_get_posts', $editor, 'filterListQuery');
        // A real [object, method] pair: tests/Integration/verify-plugin.php swaps it out by instance.
        add_filter('posts_where', [$c->eventEditor(), 'filterNextDateWhere'], 10, 2);
        $this->hook('rest_pre_insert_adct_event', $editor, 'validateRestRequest', 10, 2);
        $this->hook('rest_after_insert_adct_event', $editor, 'markRestFeaturedChoice', 10, 2);
        // Issue #172: promoting source material is its own action and nonce, never a bulk one.
        $this->hook('admin_post_' . EventEditor::PROMOTE_SOURCE_MATERIAL_ACTION, $editor, 'handlePromoteSourceMaterial');
        $this->hook('admin_post_' . EventEditor::REMOVE_SOURCE_MATERIAL_ACTION, $editor, 'handleRemoveSourceMaterial');
    }

    private function review(): void
    {
        $c = $this->context;
        $page = $c->reviewQueuePage(...);
        $queue = $c->frontEndApprovalQueue(...);
        $login = $c->magicLinkLoginRequestPage(...);

        $c->reviewerNotificationPreference()->registerHooks();
        $this->hook('admin_enqueue_scripts', $page, 'enqueueDetailAssets');
        $this->hook('admin_enqueue_scripts', $page, 'enqueueDetailOcrAssets');
        $this->hook('admin_post_adct_pi_review_bulk', $page, 'handleBulk');
        $this->hook('admin_post_adct_pi_candidate_save', $page, 'handleSave');
        $this->hook('admin_post_adct_pi_candidate_raw_message', $page, 'handleRawMessage');
        $this->hook('admin_post_adct_pi_candidate_attachment', $page, 'handleAttachment');
        $this->hook('admin_post_' . ReviewQueuePage::PROMOTE_SOURCE_ACTION, $page, 'handlePromoteSource');
        $this->hook('admin_post_' . ReviewQueuePage::CREATE_MANUAL_ACTION, $page, 'handleCreateManual');
        $this->hook('admin_post_' . ReviewQueuePage::RESOLVE_MATCH_ACTION, $page, 'handleResolveMatch');
        $this->hook('admin_post_' . ReviewQueuePage::RESEND_CONFIRMATION_ACTION, $page, 'handleResendConfirmation');

        // #72: deans use the queue on the front end (ADR 0007), never wp-admin.
        $this->hook('init', $queue, 'register', 11);
        $this->hook('admin_post_' . FrontEndApprovalQueue::BULK_ACTION, $queue, 'handleBulk');
        $this->hook('admin_post_' . FrontEndApprovalQueue::SAVE_ACTION, $queue, 'handleSave');
        $this->hook('admin_post_' . FrontEndApprovalQueue::REVERT_ACTION, $queue, 'handleRevertRequest');
        $this->hook('init', $login, 'register', 11);
        $this->hook('admin_post_' . MagicLinkLoginRequestPage::ACTION, $login, 'handleRequest');
        // Signed-out deans are the point: admin-post.php runs only the nopriv hook for them.
        $this->hook('admin_post_nopriv_' . MagicLinkLoginRequestPage::ACTION, $login, 'handleRequest');
    }

    private function intake(): void
    {
        $c = $this->context;
        $parser = $c->parserPage(...);
        $mailboxes = $c->mailboxesPage(...);

        $this->hook('admin_init', $parser, 'maybeHandleSettings');
        $this->hook('admin_enqueue_scripts', $parser, 'enqueueOcrAssets');
        $this->hook('admin_post_adct_pi_save_mailbox', $mailboxes, 'handleSaveMailbox');
        $this->hook('admin_post_adct_pi_test_mailbox', $mailboxes, 'handleTestConnection');
        $this->hook('admin_post_adct_pi_create_mailbox_processed_folder', $mailboxes, 'handleCreateProcessedFolder');
        $this->hook('admin_post_adct_pi_reprocess_inbound_messages', $c->inboundMessagesPage(...), 'handleReprocess');
        $this->hook('admin_post_' . AttachmentImageEndpoint::ACTION, $c->attachmentImageEndpoint(...), 'handleRequest');
    }

    private function directory(): void
    {
        $c = $this->context;
        $parishes = $c->parishesPage(...);
        $deaneries = $c->deaneriesPage(...);

        $this->hook('admin_post_adct_pi_save_parish', $parishes, 'handleSaveParish');
        $this->hook('admin_post_adct_pi_bulk_assign_parishes', $parishes, 'handleBulkAssign');
        $this->hook('admin_post_adct_pi_venue_action', $parishes, 'handleVenueAction');
        $this->hook('admin_post_adct_pi_venue_backfill', $parishes, 'handleVenueBackfill');
        $this->hook('admin_post_adct_pi_parish_contact', $parishes, 'handleContactAction');
        $this->hook('admin_post_adct_pi_directory_import_preview', $parishes, 'handleImportPreview');
        $this->hook('admin_post_adct_pi_directory_import_confirm', $parishes, 'handleImportConfirm');
        $this->hook('admin_post_adct_pi_directory_export', $parishes, 'handleExport');
        $this->hook('admin_post_adct_pi_save_source', $c->sourcesPage(...), 'handleSaveSource');
        $this->hook('admin_post_adct_pi_save_deanery', $deaneries, 'handleSaveDeanery');
        $this->hook('admin_post_adct_pi_deactivate_deanery', $deaneries, 'handleDeactivateDeanery');
        $this->hook('admin_post_adct_pi_deanery_approver', $deaneries, 'handleApproverAction');
        $this->hook('admin_post_adct_pi_sender_action', $c->sendersPage(...), 'handleAction');
    }

    /** Registration order here is the order of the Parish Intake submenu. */
    private function adminMenus(): void
    {
        $c = $this->context;

        foreach ([
            $c->parserPage(...),
            $c->deaneriesPage(...),
            $c->parishesPage(...),
            $c->sendersPage(...),
            $c->sourcesPage(...),
            $c->mailboxesPage(...),
            $c->inboundMessagesPage(...),
            $c->reviewQueuePage(...),
            $c->outboundMailPage(...),
            $c->scheduledJobsPage(...),
            $c->healthPage(...),
            $c->auditLogPage(...),
        ] as $page) {
            $this->hook('admin_menu', $page, 'registerMenu');
        }
    }

    private function ops(): void
    {
        $c = $this->context;
        $outbound = $c->outboundMailPage(...);
        $jobs = $c->scheduledJobsPage(...);

        add_filter('show_admin_bar', [$this, 'hideAdminBarForPortalRoles']);
        add_filter('auth_cookie_expiration', [$this, 'authCookieExpiration'], 10, 3);
        $c->adminHelp()->register();
        $this->hook('admin_post_adct_pi_health_check_now', $c->healthPage(...), 'handleCheckNow');
        add_action('init', [$this, 'checkHealthAlerts'], 20);
        add_action('admin_init', [$this, 'maybeUpgradeRoles'], 1);
        add_action('admin_init', [$this, 'restrictWpAdminForPortalRoles'], 2);
        add_action('admin_init', [$this, 'maybeRunDatabaseMigrations'], 5);
        // WP-Cron never fires admin_init; upgrade before any job reads a new column.
        add_action('init', [$this, 'maybeRunDatabaseMigrationsForCron'], 1);
        $this->hook('admin_init', $outbound, 'maybeHandleSettings');
        $this->hook('admin_post_adct_pi_run_job', $jobs, 'handleRunNow');
        add_action('admin_notices', [$this, 'renderMigrationNotice']);
        $this->hook('admin_notices', $outbound, 'renderAdminNotice');
        $this->hook('admin_notices', $jobs, 'renderResultNotice');
        $c->jobScheduler()->registerHooks();
    }

    public function maybeRunDatabaseMigrations(): void
    {
        $this->context->schemaInstaller()->run();
        Secrets::stopAutoloadingStoredSecrets();
    }

    public function maybeRunDatabaseMigrationsForCron(): void
    {
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            $this->maybeRunDatabaseMigrations();
        }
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
        if (! is_admin() || (defined('DOING_AJAX') && DOING_AJAX) || self::isAdminPostRequest()) {
            return;
        }

        $user = wp_get_current_user();

        if (
            ! ($user instanceof \WP_User)
            || (int) $user->ID === 0
            || ! self::hasPortalOnlyRole($user)
            || current_user_can('edit_posts')
        ) {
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

    public function hideAdminBarForPortalRoles(bool $show): bool
    {
        $user = wp_get_current_user();

        if (! ($user instanceof \WP_User) || ! self::hasPortalOnlyRole($user) || current_user_can('edit_posts')) {
            return $show;
        }

        return false;
    }

    public function renderMigrationNotice(): void
    {
        if (! function_exists('current_user_can') || ! current_user_can(Capabilities::MANAGE_SETTINGS)) {
            return;
        }

        $message = get_option(SchemaInstaller::ERROR_OPTION, '');

        if (! is_string($message) || $message === '') {
            return;
        }
        ?>
        <div class="notice notice-error"><p><?php echo esc_html($message); ?></p></div>
        <?php
    }

    /**
     * ADR 0007: only the two portal roles get the long cookie, so staff keep
     * WordPress's own expiry. An absurd constant falls back to the default.
     */
    public function authCookieExpiration(int $expiration, int $userId, bool $remember = false): int
    {
        unset($remember);

        $days = defined('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS')
            ? constant('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS')
            : self::DEFAULT_AUTH_COOKIE_LIFETIME_DAYS;

        if (! is_numeric($days) || (int) $days < 1) {
            error_log(
                '[ADCT Parish Intake] Ignoring ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS; using the default of '
                . self::DEFAULT_AUTH_COOKIE_LIFETIME_DAYS . ' days.'
            );
            $days = self::DEFAULT_AUTH_COOKIE_LIFETIME_DAYS;
        }

        $user = get_userdata($userId);
        if (! $user instanceof \WP_User || ! self::hasPortalOnlyRole($user)) {
            return $expiration;
        }

        return (int) $days * DAY_IN_SECONDS;
    }

    private static function isAdminPostRequest(): bool
    {
        return isset($_SERVER['PHP_SELF'])
            && is_string($_SERVER['PHP_SELF'])
            && basename($_SERVER['PHP_SELF']) === 'admin-post.php';
    }

    private static function hasPortalOnlyRole(\WP_User $user): bool
    {
        return in_array('parish_contact', $user->roles, true)
            || in_array('deanery_approver', $user->roles, true);
    }
}
