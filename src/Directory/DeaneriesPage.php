<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Approval\ApproverSettings;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Directory\ParishDataValidator;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use DomainException;
use InvalidArgumentException;

/** Deaneries and their approvers (ADR 0008): parishes without an active approver go to reviewers only. */
final class DeaneriesPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-deaneries';
    protected const CAPABILITY = Capabilities::MANAGE_DIRECTORY;
    protected const DENIED = 'You do not have permission to manage deaneries.';
    private const NAMES = ['dean_name' => 'Dean display name', 'vice_dean_name' => 'Vice-dean display name', 'secretary_name' => 'Secretary display name'];

    public function __construct(
        private DeaneryRepository $deaneries,
        private DeaneryApproverRepository $approvers,
        private ClockInterface $clock
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Deaneries', 'Deaneries', self::CAPABILITY, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        match (sanitize_key($this->getText('action'))) {
            'add' => $this->renderForm(null),
            'edit' => $this->renderForm($this->existing(absint($this->getText('id')))),
            default => $this->renderList(),
        };
    }

    public function handleSaveDeanery(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_save_deanery', 'deanery_nonce');
        $id = absint($this->postText('deanery_id'));
        $values = ['name' => sanitize_text_field($this->postText('name')), 'slug' => sanitize_title($this->postText('slug'))];
        foreach (array_keys(self::NAMES) as $field) {
            $values[$field] = sanitize_text_field($this->postText($field));
            $values[$field] = $values[$field] === '' ? null : $values[$field];
        }
        $values += ['status' => sanitize_key($this->postText('status')), 'updated_at' => self::utcTimestamp($this->clock)];
        if ($id > 0) {
            $this->existing($id);
        }
        if ($values['name'] === '' || ! ParishDataValidator::isValidSlug($values['slug'])) {
            self::fail('Enter a deanery name and a valid slug.');
        }
        if (! in_array($values['status'], ParishDataValidator::STATUSES, true)) {
            self::fail('Choose active or inactive for the deanery status.');
        }
        $sameSlug = $this->deaneries->findBySlug($values['slug']);
        if ($sameSlug !== null && (int) ($sameSlug['id'] ?? 0) !== $id) {
            self::fail('A deanery with that slug already exists.');
        }
        $id > 0 ? $this->deaneries->update($id, $values) : $this->deaneries->insert($values + ['created_at' => $values['updated_at']]);
        $this->redirect(['saved' => 1]);
    }

    public function handleDeactivateDeanery(): void
    {
        $this->requireCapability();
        $id = absint($this->postText('deanery_id'));
        check_admin_referer('adct_pi_deactivate_deanery_' . $id, 'deanery_nonce');
        $this->existing($id);
        $this->deaneries->update($id, ['status' => 'inactive', 'updated_at' => self::utcTimestamp($this->clock)]);
        $this->redirect(['deactivated' => 1]);
    }

    public function handleApproverAction(): void
    {
        $this->requireCapability();
        $action = sanitize_key($this->postText('approver_action'));
        $deaneryId = absint($this->postText('deanery_id'));
        if (! in_array($action, ['save', 'deactivate'], true)) {
            self::fail('Choose a valid approver action.');
        }
        $this->existing($deaneryId);
        $assignmentId = absint($this->postText('assignment_id'));
        check_admin_referer(self::approverNonce($action, $deaneryId, $assignmentId), 'approver_nonce');
        $now = self::utcTimestamp($this->clock);
        try {
            if ($action === 'deactivate') {
                $this->approvers->deactivateAssignment($assignmentId, $deaneryId, $now);
                $this->redirect(['action' => 'edit', 'id' => $deaneryId, 'approver_deactivated' => 1]);
            }
            $settings = new ApproverSettings(
                $this->postText('approval_email'),
                sanitize_text_field($this->postText('label')),
                sanitize_key($this->postText('notify_mode')),
                $this->postText('reminders_enabled') === '1',
                $this->postText('active') === '1'
            );
            match ($assignmentId > 0 ? 'update' : sanitize_key($this->postText('user_source'))) {
                'update' => $this->approvers->updateAssignment($assignmentId, $deaneryId, $settings, $now),
                'existing' => $this->approvers->assignExistingUser($deaneryId, absint($this->postText('wp_user_id')), $settings, $now),
                'create' => $this->approvers->createUserAndAssign($deaneryId, $this->postText('new_user_login'), $this->postText('new_user_email'), $settings, $now),
                default => throw new InvalidArgumentException('Choose an existing user or create a new account.'),
            };
        } catch (DomainException | InvalidArgumentException $failure) {
            wp_die(esc_html($failure->getMessage()), esc_html__('Approver update failed', 'adct-parish-intake'), ['response' => 400]);
        }
        $this->redirect(['action' => 'edit', 'id' => $deaneryId, 'approver_saved' => 1]);
    }

    private function renderList(): void
    {
        $deaneries = $this->deaneries->findAllWithActiveApproverCounts();
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Deaneries</h1>
            <a class="page-title-action" href="<?php echo esc_url($this->pageUrl(['action' => 'add'])); ?>">Add deanery</a>
            <hr class="wp-header-end" />
            <?php $this->renderNotices(); ?>
            <p>Parishes with no deanery, or whose deanery has no active approver, go to archdiocese reviewers only.</p>
            <table class="widefat striped">
                <thead><tr><th scope="col">Deanery</th><th scope="col">Display names</th><th scope="col">Status</th><th scope="col">Approval route</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    <?php if ($deaneries === []) : ?>
                        <tr><td colspan="5">No deaneries have been added.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($deaneries as $deanery) : ?>
                        <?php
                        $id = (int) ($deanery['id'] ?? 0);
                        $status = (string) ($deanery['status'] ?? 'inactive');
                        $names = array_filter(array_map(static fn (string $field): string => (string) ($deanery[$field] ?? ''), array_keys(self::NAMES)), static fn (string $value): bool => trim($value) !== '');
                        ?>
                        <tr>
                            <td>
                                <strong><a href="<?php echo esc_url($this->pageUrl(['action' => 'edit', 'id' => $id])); ?>"><?php echo esc_html((string) ($deanery['name'] ?? '')); ?></a></strong>
                                <br /><code><?php echo esc_html((string) ($deanery['slug'] ?? '')); ?></code>
                            </td>
                            <td><?php echo esc_html(implode(' / ', $names)); ?></td>
                            <td><?php echo esc_html(ucfirst($status)); ?></td>
                            <td><?php echo esc_html(self::routeSummary($status, (int) ($deanery['active_approver_count'] ?? 0))); ?></td>
                            <td>
                                <?php if ($status === 'active') : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <input type="hidden" name="action" value="adct_pi_deactivate_deanery" />
                                        <input type="hidden" name="deanery_id" value="<?php echo esc_attr((string) $id); ?>" />
                                        <?php wp_nonce_field('adct_pi_deactivate_deanery_' . $id, 'deanery_nonce'); ?>
                                        <button class="button button-secondary" type="submit">Deactivate</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /** @param array<string, mixed>|null $record */
    private function renderForm(?array $record): void
    {
        $id = (int) ($record['id'] ?? 0);
        $status = (string) ($record['status'] ?? 'active');
        $fields = ['name' => 'Name', 'slug' => 'Slug'] + self::NAMES;
        ?>
        <div class="wrap">
            <h1><?php echo $record === null ? 'Add deanery' : 'Edit deanery'; ?></h1>
            <p><a href="<?php echo esc_url($this->pageUrl()); ?>">&larr; Back to deaneries</a></p>
            <?php $this->renderNotices(); ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="adct_pi_save_deanery" />
                <input type="hidden" name="deanery_id" value="<?php echo esc_attr((string) $id); ?>" />
                <?php wp_nonce_field('adct_pi_save_deanery', 'deanery_nonce'); ?>
                <table class="form-table" role="presentation">
                    <?php foreach ($fields as $field => $label) : ?>
                        <?php $fieldId = 'deanery-' . str_replace(['_name', '_'], ['', '-'], $field); ?>
                        <tr>
                            <th scope="row"><label for="<?php echo esc_attr($fieldId); ?>"><?php echo esc_html($label); ?></label></th>
                            <td><input id="<?php echo esc_attr($fieldId); ?>" class="regular-text" name="<?php echo esc_attr($field); ?>" type="text" maxlength="191"<?php echo isset(self::NAMES[$field]) ? '' : ' required'; ?> value="<?php echo esc_attr((string) ($record[$field] ?? '')); ?>" /></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr>
                        <th scope="row"><label for="deanery-status">Status</label></th>
                        <td>
                            <select id="deanery-status" name="status">
                                <option value="active" <?php selected($status, 'active'); ?>>Active</option>
                                <option value="inactive" <?php selected($status, 'inactive'); ?>>Inactive</option>
                            </select>
                            <p class="description">Inactive deaneries route to archdiocese reviewers only. Re-activate a deanery here.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button($record === null ? 'Add deanery' : 'Save deanery'); ?>
            </form>
            <?php if ($record === null) : ?>
                <p>Save the deanery before assigning approvers.</p>
            <?php else : ?>
                <?php $this->renderApprovers($id); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function renderApprovers(int $deaneryId): void
    {
        $assignments = $this->approvers->findForDeanery($deaneryId);
        ?>
        <hr />
        <h2>Deanery approvers</h2>
        <p>Each approver needs a WordPress user, approval email, label, notification mode and reminder setting. Creating a user assigns a random password and sends no notification email. The approval email may differ from the WordPress account email.</p>
        <?php if (isset($_GET['approver_saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Deanery approver saved.</p></div>
        <?php endif; ?>
        <?php if (isset($_GET['approver_deactivated'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Deanery approver deactivated.</p></div>
        <?php endif; ?>
        <?php if ($assignments === []) : ?>
            <p>No approvers are assigned. Parishes in this deanery go to archdiocese reviewers only.</p>
        <?php endif; ?>
        <?php foreach ($assignments as $assignment) : ?>
            <?php
            $assignmentId = (int) ($assignment['id'] ?? 0);
            $wpUserId = (int) ($assignment['wp_user_id'] ?? 0);
            $userLogin = trim((string) ($assignment['user_login'] ?? ''));
            $userLabel = trim((string) ($assignment['user_display_name'] ?? '')) ?: $userLogin ?: 'WordPress user #' . $wpUserId . ' (account unavailable)';
            $active = (int) ($assignment['active'] ?? 0) === 1;
            ?>
            <hr />
            <h3><?php echo esc_html($userLabel); ?> — <?php echo $active ? 'Active' : 'Inactive'; ?></h3>
            <?php if ($userLogin !== '') : ?>
                <p><code><?php echo esc_html($userLogin); ?></code> (user #<?php echo esc_html((string) $wpUserId); ?>)</p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php $this->renderApproverHidden('save', $deaneryId, $assignmentId); ?>
                <table class="form-table" role="presentation">
                    <?php self::renderSettingsFields('approver-' . $assignmentId, (string) ($assignment['email'] ?? ''), (string) ($assignment['label'] ?? ''), (string) ($assignment['notify_mode'] ?? Approver::NOTIFY_EACH), (int) ($assignment['reminders_enabled'] ?? 1) === 1, $active); ?>
                </table>
                <?php submit_button('Save approver', 'secondary'); ?>
            </form>
            <?php if ($active) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php $this->renderApproverHidden('deactivate', $deaneryId, $assignmentId); ?>
                    <button class="button button-secondary" type="submit">Deactivate approver</button>
                </form>
            <?php endif; ?>
        <?php endforeach; ?>
        <hr />
        <h3>Add an approver</h3>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php $this->renderApproverHidden('save', $deaneryId, 0); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="approver-user-source">WordPress user</label></th>
                    <td><select id="approver-user-source" name="user_source"><option value="existing">Assign an existing user</option><option value="create">Create a new user</option></select></td>
                </tr>
                <tr>
                    <th scope="row"><label for="approver-wp-user">Existing user</label></th>
                    <td>
                        <select id="approver-wp-user" name="wp_user_id">
                            <option value="0">Choose a WordPress user</option>
                            <?php foreach (get_users(['orderby' => 'display_name', 'order' => 'ASC']) as $user) : ?>
                                <?php if ($user instanceof \WP_User) : ?>
                                    <option value="<?php echo esc_attr((string) $user->ID); ?>"><?php echo esc_html((trim((string) $user->display_name) ?: (string) $user->user_login) . ' (' . (string) $user->user_email . ')'); ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="approver-new-user-login">New username</label></th>
                    <td><input id="approver-new-user-login" class="regular-text" name="new_user_login" type="text" maxlength="60" autocomplete="off" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="approver-new-user-email">New account email</label></th>
                    <td><input id="approver-new-user-email" class="regular-text" name="new_user_email" type="email" maxlength="100" autocomplete="off" /></td>
                </tr>
                <?php self::renderSettingsFields('approver-new', '', '', Approver::NOTIFY_EACH, true, true); ?>
            </table>
            <p class="description">Only the selected user source is used. New accounts receive a random password; no WordPress new-user notification or other email is sent.</p>
            <?php submit_button('Add approver', 'secondary'); ?>
        </form>
        <?php
    }

    private function renderApproverHidden(string $action, int $deaneryId, int $assignmentId): void
    {
        ?>
        <input type="hidden" name="action" value="adct_pi_deanery_approver" />
        <input type="hidden" name="approver_action" value="<?php echo esc_attr($action); ?>" />
        <input type="hidden" name="deanery_id" value="<?php echo esc_attr((string) $deaneryId); ?>" />
        <input type="hidden" name="assignment_id" value="<?php echo esc_attr((string) $assignmentId); ?>" />
        <?php
        wp_nonce_field(self::approverNonce($action, $deaneryId, $assignmentId), 'approver_nonce');
    }

    private static function renderSettingsFields(string $prefix, string $email, string $label, string $notifyMode, bool $reminders, bool $active): void
    {
        ?>
        <tr>
            <th scope="row"><label for="<?php echo esc_attr($prefix . '-email'); ?>">Approval email</label></th>
            <td><input id="<?php echo esc_attr($prefix . '-email'); ?>" class="regular-text" name="approval_email" type="email" maxlength="191" required value="<?php echo esc_attr($email); ?>" /></td>
        </tr>
        <tr>
            <th scope="row"><label for="<?php echo esc_attr($prefix . '-label'); ?>">Approver label</label></th>
            <td><input id="<?php echo esc_attr($prefix . '-label'); ?>" class="regular-text" name="label" type="text" maxlength="191" required value="<?php echo esc_attr($label); ?>" /></td>
        </tr>
        <tr>
            <th scope="row"><label for="<?php echo esc_attr($prefix . '-notify-mode'); ?>">Notifications</label></th>
            <td>
                <select id="<?php echo esc_attr($prefix . '-notify-mode'); ?>" name="notify_mode">
                    <option value="<?php echo esc_attr(Approver::NOTIFY_EACH); ?>" <?php selected($notifyMode, Approver::NOTIFY_EACH); ?>>Each item</option>
                    <option value="<?php echo esc_attr(Approver::NOTIFY_DIGEST); ?>" <?php selected($notifyMode, Approver::NOTIFY_DIGEST); ?>>Daily digest</option>
                </select>
            </td>
        </tr>
        <tr><th scope="row">Reminders</th><td><label><input name="reminders_enabled" type="checkbox" value="1" <?php checked($reminders, true); ?> /> Send reminders to this approver</label></td></tr>
        <tr><th scope="row">Assignment</th><td><label><input name="active" type="checkbox" value="1" <?php checked($active, true); ?> /> Active approver</label></td></tr>
        <?php
    }

    private function renderNotices(): void
    {
        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Deanery details saved.</p></div>';
        }
        if (isset($_GET['deactivated'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Deanery deactivated. Its parishes now route to archdiocese reviewers only.</p></div>';
        }
    }

    /** @return array<string, mixed> */
    private function existing(int $id): array
    {
        return ($id > 0 ? $this->deaneries->findById($id) : null) ?? wp_die(esc_html__('The deanery could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
    }

    private static function routeSummary(string $status, int $approvers): string
    {
        return match (true) {
            $status !== 'active' => 'Inactive — reviewers only',
            $approvers === 0 => 'No active approver — reviewers only',
            default => $approvers . ' active approver' . ($approvers === 1 ? '' : 's') . ' plus reviewers',
        };
    }

    private static function approverNonce(string $action, int $deaneryId, int $assignmentId): string
    {
        return $action === 'deactivate'
            ? 'adct_pi_deactivate_deanery_approver_' . $deaneryId . '_' . $assignmentId
            : 'adct_pi_save_deanery_approver_' . $deaneryId . '_' . ($assignmentId > 0 ? $assignmentId : 'new');
    }

    private static function fail(string $message): never
    {
        wp_die(esc_html__($message, 'adct-parish-intake'), '', ['response' => 400]);
        exit;
    }
}
