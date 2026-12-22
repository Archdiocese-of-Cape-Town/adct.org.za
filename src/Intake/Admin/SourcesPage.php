<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Admin;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Intake\SourceRepository;
use DomainException;
use InvalidArgumentException;

/** The Sources screen (archdiocese-wide sources and a read-only list of parish ones) and the parish Sources tab. */
final class SourcesPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-sources';
    protected const CAPABILITY = Capabilities::MANAGE_DIRECTORY;
    protected const DENIED = 'You do not have permission to manage sources.';
    private const PAGE_SIZE = 20;

    public function __construct(
        private SourceRepository $sources,
        private ParishRepository $parishes,
        private ?AuditLogRepository $audit = null,
        private ActorResolver $actors = new ActorResolver()
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Sources', 'Sources', Capabilities::MANAGE_DIRECTORY, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        $action = sanitize_key($this->getText('action'));
        if ($action === 'add' || $action === 'edit') {
            $source = $action === 'edit' ? $this->sources->findSource(absint($this->getText('id'))) : null;
            if ($action === 'edit' && ($source === null || $source->parishId !== null)) {
                wp_die(esc_html__('Only archdiocese-wide sources can be edited here. Edit parish sources from the parish Sources tab.', 'adct-parish-intake'), '', ['response' => 404]);
            }
            ?>
            <div class="wrap">
                <h1><?php echo $source === null ? 'Add archdiocese-wide source' : 'Edit archdiocese-wide source'; ?></h1>
                <p><a href="<?php echo esc_url($this->pageUrl()); ?>">&larr; Back to sources</a></p>
                <p>Archdiocese-wide sources are not tied to a parish. Their official/monitored roles do not have a one-official-source limit.</p>
                <?php $this->renderSourceForm($source, null); ?>
            </div>
            <?php
            return;
        }

        $filters = $this->filters();
        $page = $this->queryPage();
        $total = $this->sources->countForAdmin($filters);
        $rows = $this->sources->findForAdmin($filters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Sources</h1>
            <a class="page-title-action" href="<?php echo esc_url($this->pageUrl(['action' => 'add'])); ?>">Add archdiocese-wide source</a>
            <hr class="wp-header-end" />
            <?php if (isset($_GET['saved'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Source saved.</p></div>
            <?php endif; ?>
            <p>Parish sources are listed here for monitoring and are edited from the parish's Sources tab. Archdiocese-wide sources have no one-official-source limit.</p>
            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>" />
                <p class="search-box">
                    <label class="screen-reader-text" for="source-search">Search sources</label>
                    <input type="search" id="source-search" name="search" value="<?php echo esc_attr($filters['search']); ?>" />
                    <input type="submit" class="button" value="Search sources" />
                </p>
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <label class="screen-reader-text" for="source-parish-filter">Filter by parish</label>
                        <select id="source-parish-filter" name="parish_id">
                            <option value="">All parishes</option>
                            <option value="0" <?php selected($filters['parish_id'], 0); ?>>Archdiocese-wide</option>
                            <?php foreach ($this->parishes->findAllForImport() as $parish) : ?>
                                <option value="<?php echo esc_attr((string) $parish['id']); ?>" <?php selected($filters['parish_id'], (int) $parish['id']); ?>><?php echo esc_html((string) $parish['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php foreach (['type' => ['types', SourceType::values()], 'role' => ['roles', SourceRole::values()], 'status' => ['statuses', SourceStatus::values()]] as $name => [$plural, $values]) : ?>
                            <label class="screen-reader-text" for="source-<?php echo esc_attr($name); ?>-filter">Filter by <?php echo esc_html($name === 'type' ? 'source type' : $name); ?></label>
                            <select id="source-<?php echo esc_attr($name); ?>-filter" name="<?php echo esc_attr($name); ?>">
                                <option value="">All <?php echo esc_html($plural); ?></option>
                                <?php $this->renderOptions($values, $filters[$name]); ?>
                            </select>
                        <?php endforeach; ?>
                        <button type="submit" class="button">Filter</button>
                    </div>
                    <br class="clear" />
                </div>
            </form>
            <table class="widefat striped">
                <thead><tr><th scope="col">Scope</th><th scope="col">Source</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Poll interval</th><th scope="col">Health</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                        <tr><td colspan="7">No sources match these filters.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row) : ?>
                        <?php $parishId = ($row['parish_id'] ?? '') === '' || $row['parish_id'] === null ? null : (int) $row['parish_id']; ?>
                        <tr>
                            <td>
                                <?php if ($parishId === null) : ?>
                                    Archdiocese-wide
                                <?php else : ?>
                                    <a href="<?php echo esc_url($this->parishSourcesUrl($parishId)); ?>"><?php echo esc_html((string) ($row['parish_name'] ?? 'Parish')); ?></a>
                                <?php endif; ?>
                            </td>
                            <td><strong><?php echo esc_html($this->label((string) ($row['type'] ?? ''))); ?></strong><br /><code><?php echo esc_html((string) ($row['identifier'] ?? '')); ?></code></td>
                            <td><?php echo esc_html($this->label((string) ($row['role'] ?? ''))); ?><?php if ((int) ($row['trusted'] ?? 0) === 1) : ?><br />Trusted<?php endif; ?></td>
                            <td><?php echo esc_html($this->label((string) ($row['status'] ?? ''))); ?></td>
                            <td><?php echo esc_html(self::pollInterval($row['poll_interval_minutes'] ?? null, (string) ($row['type'] ?? ''))); ?></td>
                            <td><?php $this->renderHealth($row['last_checked_at'] ?? null, $row['last_success_at'] ?? null, $row['last_item_at'] ?? null, (int) ($row['consecutive_failures'] ?? 0), $row['last_error'] ?? null); ?></td>
                            <td>
                                <?php if ($parishId === null) : ?>
                                    <a class="button button-secondary" href="<?php echo esc_url($this->pageUrl(['action' => 'edit', 'id' => (int) $row['id']])); ?>">Edit</a>
                                <?php else : ?>
                                    <a class="button button-secondary" href="<?php echo esc_url($this->parishSourcesUrl($parishId)); ?>">Edit in parish</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php $this->renderPrevNext(array_filter($filters, static fn (mixed $value): bool => $value !== null && $value !== ''), $page, (int) ceil($total / self::PAGE_SIZE), $total . ' sources'); ?>
            <p class="description">Health is read-only. Calendar (ICS), PDF and RSS sources are fetched by the <strong>Poll calendar, PDF and web feed sources</strong> job when their poll interval has passed. Calendar and PDF events go to the review queue; events found in an RSS feed are first put to the parish's verified contact ("found on X, publish?"). Facebook and WhatsApp sources are not configured and are never polled; other source types are not polled.</p>
        </div>
        <?php
    }

    public function renderParishTab(int $parishId): void
    {
        $sources = $this->sources->findForParish($parishId);
        ?>
        <p>Choose one official source for this parish. Setting another source to Official demotes the previous one to Monitored. Calendar (ICS), PDF and RSS sources are fetched on their poll interval; health below is updated by that job. Events found in an RSS feed are first put to the parish's most recently heard-from verified contact, then to an approver. Facebook and WhatsApp sources are not configured yet.</p>
        <?php if (isset($_GET['source_saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Parish source saved.</p></div>
        <?php endif; ?>
        <?php if ($sources === []) : ?>
            <p>No sources are recorded for this parish yet.</p>
        <?php endif; ?>
        <?php foreach ($sources as $source) : ?>
            <section class="postbox" style="padding: 12px 16px; margin-top: 16px;">
                <h2 class="hndle"><?php echo esc_html($this->label($source->type)); ?>: <code><?php echo esc_html($source->identifier); ?></code></h2>
                <p class="description">
                    Role: <?php echo esc_html($this->label($source->role)); ?>
                    · Status: <?php echo esc_html($this->label($source->status)); ?>
                    · Poll interval: <?php echo esc_html(self::pollInterval($source->pollIntervalMinutes, $source->type)); ?>
                    <?php if ($source->trusted) : ?>· Trusted<?php endif; ?>
                </p>
                <?php $this->renderHealth($source->lastCheckedAt, $source->lastSuccessAt, $source->lastItemAt, $source->consecutiveFailures, $source->lastError); ?>
                <details><summary>Edit source</summary><?php $this->renderSourceForm($source, $parishId); ?></details>
            </section>
        <?php endforeach; ?>
        <hr />
        <h2>Add a source</h2>
        <?php
        $this->renderSourceForm(null, $parishId);
    }

    public function handleSaveSource(): void
    {
        $this->requireCapability();
        $sourceId = absint($this->postText('source_id'));
        $parishText = trim($this->postText('parish_id'));
        if (preg_match('/^\d+$/D', $parishText) !== 1) {
            wp_die(esc_html__('The source parish selection is invalid.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        $parishId = (int) $parishText > 0 ? (int) $parishText : null;
        check_admin_referer(self::nonceAction($parishId, $sourceId), 'source_nonce');
        if ($parishId !== null && $this->parishes->findById($parishId) === null) {
            wp_die(esc_html__('The parish could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
        }
        $current = $sourceId > 0 ? $this->sources->findSource($sourceId) : null;
        if ($sourceId > 0 && $current === null) {
            wp_die(esc_html__('The source could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
        }
        if ($current !== null && $current->parishId !== $parishId) {
            wp_die(esc_html__('This source can only be edited from its current scope.', 'adct-parish-intake'), '', ['response' => 403]);
        }
        $interval = trim($this->postText('poll_interval_minutes'));
        if ($interval !== '' && preg_match('/^\d+$/D', $interval) !== 1) {
            wp_die(esc_html__('Enter a whole-number poll interval in minutes.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        // ADR 0031: only a settings manager may vouch for a feed; anyone else keeps the stored value.
        // A new address loses that trust unless the same person can vouch again.
        $type = sanitize_key($this->postText('type'));
        $identifier = sanitize_text_field($this->postText('identifier'));
        $sameFeed = $current !== null && $current->type === $type && $current->identifier === trim($identifier);
        $trusted = current_user_can(Capabilities::MANAGE_SETTINGS)
            ? $this->postText('trusted') === '1'
            : $sameFeed && $current->trusted;
        try {
            if (! $sameFeed) {
                SourceType::assertHttpsFeed($type, $identifier);
            }
            $saved = $this->sources->save(new Source(
                $sourceId,
                $parishId,
                $type,
                $identifier,
                sanitize_key($this->postText('role')),
                sanitize_key($this->postText('status')),
                $interval === '' ? null : (int) $interval,
                trusted: $trusted
            ));
        } catch (DomainException | InvalidArgumentException $failure) {
            wp_die(esc_html($failure->getMessage()), esc_html__('Source update failed', 'adct-parish-intake'), ['response' => 400]);
        }
        if ($saved->trusted !== ($current->trusted ?? false)) {
            $this->audit?->write($this->actors->actor(), AuditAction::SOURCE_TRUST_CHANGED, AuditSubjectType::SOURCE, $saved->id, [
                'trusted' => $saved->trusted, 'type' => $saved->type, 'parish_id' => $saved->parishId,
            ]);
        }
        if ($parishId === null) {
            $this->redirect(['saved' => 1]);
        }
        wp_safe_redirect($this->parishSourcesUrl($parishId, ['source_saved' => 1]));
        exit;
    }

    private function renderSourceForm(?Source $source, ?int $parishId): void
    {
        $sourceId = $source?->id ?? 0;
        $type = $source?->type ?? SourceType::EMAIL;
        $interval = $source?->pollIntervalMinutes ?? ($type === SourceType::MANUAL ? null : Source::DEFAULT_POLL_INTERVAL_MINUTES);
        $prefix = 'source-' . ($sourceId > 0 ? (string) $sourceId : ($parishId === null ? 'new-global' : 'new-parish-' . $parishId));
        $id = static fn (string $field): string => esc_attr($prefix . '-' . $field);
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="adct_pi_save_source" />
            <input type="hidden" name="source_id" value="<?php echo esc_attr((string) $sourceId); ?>" />
            <input type="hidden" name="parish_id" value="<?php echo esc_attr((string) ($parishId ?? 0)); ?>" />
            <?php wp_nonce_field(self::nonceAction($parishId, $sourceId), 'source_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="<?php echo $id('type'); ?>">Type</label></th>
                    <td><select id="<?php echo $id('type'); ?>" name="type" required><?php $this->renderOptions(SourceType::values(), $type); ?></select></td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo $id('identifier'); ?>">Identifier</label></th>
                    <td>
                        <input id="<?php echo $id('identifier'); ?>" class="regular-text" name="identifier" type="text" maxlength="191" required value="<?php echo esc_attr($source?->identifier ?? ''); ?>" />
                        <p class="description">Email sources use an email address. ICS and PDF sources need an <code>https://</code> address (for Google Calendar, the "Public address in iCal format" or the secret address; change a <code>webcal://</code> link to <code>https://</code>). RSS sources need the <code>https://</code> address of the website's RSS or Atom feed (WordPress sites: the site address followed by <code>/feed/</code>). Facebook and web page sources need an HTTP or HTTPS URL but are not read yet; forwarded WhatsApp and manual sources use a label.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo $id('role'); ?>">Role</label></th>
                    <td><select id="<?php echo $id('role'); ?>" name="role" required><?php $this->renderOptions(SourceRole::values(), $source?->role ?? SourceRole::MONITORED); ?></select></td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo $id('status'); ?>">Status</label></th>
                    <td>
                        <select id="<?php echo $id('status'); ?>" name="status" required><?php $this->renderOptions(SourceStatus::values(), $source?->status ?? SourceStatus::ACTIVE); ?></select>
                        <p class="description">Five consecutive failures mark a source Unreliable unless it is Paused or Disabled. Status can also be changed here.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Trusted</th>
                    <td>
                        <label><input type="checkbox" name="trusted" value="1" <?php checked($source?->trusted ?? false); ?> <?php disabled(! current_user_can(Capabilities::MANAGE_SETTINGS)); ?> /> This calendar or PDF is the parish's own and an administrator vouches for it</label>
                        <p class="description">New events from any source always go to the review queue. A trusted parish calendar's changes and cancellations follow the site's publication rule for verified contacts, which today also means review. Only a settings manager can change this.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="<?php echo $id('poll-interval'); ?>">Poll interval (minutes)</label></th>
                    <td>
                        <input id="<?php echo $id('poll-interval'); ?>" name="poll_interval_minutes" type="number" min="<?php echo esc_attr((string) Source::MINIMUM_POLL_INTERVAL_MINUTES); ?>" max="<?php echo esc_attr((string) Source::MAXIMUM_POLL_INTERVAL_MINUTES); ?>" step="1" value="<?php echo esc_attr((string) $interval); ?>" />
                        <p class="description">Pollable sources default to 1,440 minutes (24 hours); the minimum is 10 minutes. These limits are provisional. Manual sources are not polled and keep this field blank.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button($source === null ? 'Add source' : 'Save source', 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    /** @param list<string> $values */
    private function renderOptions(array $values, string $current): void
    {
        foreach ($values as $value) {
            echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>' . esc_html($this->label($value)) . '</option>';
        }
    }

    private function renderHealth(mixed $checked, mixed $success, mixed $item, int $failures, mixed $error): void
    {
        $at = static fn (mixed $time): string => $time === null || $time === '' ? 'Not yet' : $time . ' UTC';
        ?>
        <dl class="source-health">
            <dt>Last checked</dt><dd><?php echo esc_html($at($checked)); ?></dd>
            <dt>Last success</dt><dd><?php echo esc_html($at($success)); ?></dd>
            <dt>Last item</dt><dd><?php echo esc_html($at($item)); ?></dd>
            <dt>Consecutive failures</dt><dd><?php echo esc_html((string) $failures); ?></dd>
            <dt>Last error</dt><dd><?php echo esc_html($error === null || $error === '' ? '—' : (string) $error); ?></dd>
        </dl>
        <?php
    }

    /** @return array{search: string, parish_id: int|null, type: string, role: string, status: string} */
    private function filters(): array
    {
        $parish = $this->getText('parish_id');
        $valid = fn (string $key, array $values): string => in_array($value = sanitize_key($this->getText($key)), $values, true) ? $value : '';

        return [
            'search' => sanitize_text_field($this->getText('search')),
            'parish_id' => preg_match('/^\d+$/D', $parish) === 1 ? (int) $parish : null,
            'type' => $valid('type', SourceType::values()),
            'role' => $valid('role', SourceRole::values()),
            'status' => $valid('status', SourceStatus::values()),
        ];
    }

    /** @param array<string, scalar> $arguments */
    private function parishSourcesUrl(int $parishId, array $arguments = []): string
    {
        return add_query_arg(
            ['page' => 'adct-parish-intake-parishes', 'action' => 'edit', 'id' => $parishId, 'tab' => 'sources'] + $arguments,
            admin_url('admin.php')
        );
    }

    private static function nonceAction(?int $parishId, int $sourceId): string
    {
        return 'adct_pi_source_save_' . ($parishId ?? 0) . '_' . $sourceId;
    }

    private static function pollInterval(mixed $minutes, string $type): string
    {
        if ($minutes !== null && $minutes !== '') {
            return (int) $minutes . ' minutes';
        }

        return $type === SourceType::MANUAL ? 'Not polled' : Source::DEFAULT_POLL_INTERVAL_MINUTES . ' minutes (default)';
    }
}
