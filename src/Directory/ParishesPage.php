<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Approval\ApprovalRoute;
use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Directory\CsvFormulaGuard;
use ADCT\ParishIntake\Core\Directory\EmailAddress;
use ADCT\ParishIntake\Core\Directory\ImportPlan;
use ADCT\ParishIntake\Core\Directory\ImportRow;
use ADCT\ParishIntake\Core\Directory\ParishCsvImporter;
use ADCT\ParishIntake\Core\Directory\ParishDataValidator;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Directory\Venue;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Intake\Admin\SourcesPage;
use ADCT\ParishIntake\Ops\OverdueParishesPage;
use ADCT\ParishIntake\Ops\SubjectAuditPanel;
use DomainException;
use InvalidArgumentException;

/**
 * The parish directory: list, bulk deanery assignment, CSV import/export, and per-parish tabs for details and
 * contacts, venues, sources and the contacts' audit trail.
 */
final class ParishesPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-parishes';
    protected const CAPABILITY = Capabilities::MANAGE_DIRECTORY;
    protected const DENIED = 'You do not have permission to manage the parish directory.';
    private const IMPORT_TRANSIENT_PREFIX = 'adct_pi_directory_import_';
    private const IMPORT_TYPES = ['parishes', 'deaneries'];
    private const MAXIMUM_UPLOAD_BYTES = 1048576;
    private const IMPORT_PREVIEW_TTL = 900;
    private const PAGE_SIZE = 20;
    private const TABS = ['details' => 'Parish details', 'venues' => 'Venues', 'sources' => 'Sources', 'follow_ups' => 'Follow-ups', 'activity' => 'Activity'];
    private const CONTACT_AUDIT = [
        'verify' => AuditAction::CONTACT_VERIFIED,
        'block' => AuditAction::CONTACT_BLOCKED,
        'unblock' => AuditAction::CONTACT_UNBLOCKED,
        'remove' => AuditAction::CONTACT_REMOVED,
    ];

    public function __construct(
        private ParishRepository $parishes,
        private DeaneryRepository $deaneries,
        private ParishContactRepository $contacts,
        private ContactService $contactService,
        private DirectoryImport $import,
        private ApprovalRouteResolver $routes,
        private VenueRepository $venues,
        private Venues $venueService,
        private ClockInterface $clock,
        private SourcesPage $sourcesPage,
        private ?SubjectAuditPanel $auditPanel = null,
        private ?PortalAccounts $accounts = null,
        private ?OverdueParishesPage $followUps = null
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Parishes', 'Parishes', self::CAPABILITY, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        $action = sanitize_key($this->getText('action'));
        if ($action === 'add') {
            $this->renderForm(null);

            return;
        }
        if ($action !== 'edit') {
            $this->renderList();

            return;
        }
        $parish = $this->parishes->findWithRelations(absint($this->getText('id'))) ?? self::notFound();
        $tab = sanitize_key($this->getText('tab'));
        if (! in_array($tab, ['venues', 'sources', 'follow_ups', 'activity'], true)) {
            $this->renderForm($parish);

            return;
        }
        $id = (int) ($parish['id'] ?? 0);
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(self::TABS[$tab] . ' for ' . (string) ($parish['name'] ?? '')); ?></h1>
            <p><a href="<?php echo esc_url($this->pageUrl(['action' => 'edit', 'id' => $id])); ?>">&larr; Back to parish details</a></p>
            <?php
            $this->renderTabs($id, $tab);
            match ($tab) {
                'venues' => $this->renderVenues($id),
                'sources' => $this->sourcesPage->renderParishTab($id),
                'follow_ups' => $this->followUps?->renderParishTab($id),
                'activity' => $this->renderActivity($id),
            };
            ?>
        </div>
        <?php
    }

    public function handleSaveParish(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_save_parish', 'adct_pi_save_parish_nonce');
        $id = absint($this->postText('parish_id'));
        $deaneryId = absint($this->postText('deanery_id'));
        $parentId = absint($this->postText('parent_parish_id'));
        $deaneries = $this->deaneries->findAll();
        $parishRows = $this->parishes->findAllForImport();
        $deaneryById = array_column($deaneries, null, 'id');
        $parishById = array_column($parishRows, null, 'id');
        $errors = [];
        if ($deaneryId > 0 && ! isset($deaneryById[$deaneryId])) {
            $errors[] = 'Select a deanery from the list.';
        }
        if ($parentId > 0 && ! isset($parishById[$parentId])) {
            $errors[] = 'Select a parent parish from the list.';
        }
        if ($id > 0 && $parentId === $id) {
            $errors[] = 'A parish cannot be its own parent.';
        }
        if ($id > 0 && $this->parishes->findWithRelations($id) === null) {
            self::notFound();
        }
        $input = [
            'slug' => sanitize_title($this->postText('slug')),
            'name' => sanitize_text_field($this->postText('name')),
            'area' => sanitize_text_field($this->postText('area')),
            'church' => sanitize_text_field($this->postText('church')),
            'kind' => sanitize_key($this->postText('kind')),
            'is_mother_parish' => $parentId > 0 ? 'no' : 'yes',
            'parent_slug' => (string) ($parishById[$parentId]['slug'] ?? ''),
            'deanery_slug' => (string) ($deaneryById[$deaneryId]['slug'] ?? ''),
            'address' => sanitize_textarea_field($this->postText('address')),
            'suburb' => sanitize_text_field($this->postText('suburb')),
            'latitude' => sanitize_text_field($this->postText('latitude')),
            'longitude' => sanitize_text_field($this->postText('longitude')),
            'website' => esc_url_raw($this->postText('website')),
            'phone' => sanitize_text_field($this->postText('phone')),
            'expected_cadence_days' => sanitize_text_field($this->postText('expected_cadence_days')),
            'reminders_enabled' => $this->postText('reminders_enabled') === '1' ? '1' : '0',
            'status' => sanitize_key($this->postText('status')),
            'notes' => sanitize_textarea_field($this->postText('notes')),
        ];
        $validation = (new ParishDataValidator())->validate($input, $deaneries, $parishRows);
        $errors = array_merge($errors, $validation->errors);
        if ($errors !== []) {
            wp_die(esc_html(implode(' ', $errors)), 'Invalid parish details', ['response' => 400]);
        }
        $v = $validation->values;
        foreach ($parishRows as $parish) {
            if (strtolower((string) $parish['slug']) === $v['slug'] && (int) $parish['id'] !== $id) {
                self::fail('A parish with that slug already exists.');
            }
        }
        $now = self::utcTimestamp($this->clock);
        $values = [
            'name' => $v['name'], 'slug' => $v['slug'], 'area' => $v['area'], 'church' => $v['church'], 'kind' => $v['kind'],
            'parent_parish_id' => $parentId > 0 ? $parentId : null, 'deanery_id' => $deaneryId > 0 ? $deaneryId : null,
            'address' => $v['address'], 'suburb' => $v['suburb'], 'latitude' => $v['latitude'], 'longitude' => $v['longitude'],
            'website' => $v['website'], 'phone' => $v['phone'], 'expected_cadence_days' => $v['expected_cadence_days'],
            'reminders_enabled' => $v['reminders_enabled'], 'status' => $v['status'], 'notes' => $v['notes'], 'updated_at' => $now,
        ];
        $id > 0 ? $this->parishes->update($id, $values) : $this->parishes->insert($values + ['created_at' => $now]);
        $this->redirect(['saved' => 1]);
    }

    public function handleBulkAssign(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_bulk_assign_parishes', 'bulk_assign_nonce');
        $rawIds = $_POST['parish_ids'] ?? null;
        if (! is_array($rawIds) || $rawIds === [] || count($rawIds) > 100) {
            self::fail('Select between 1 and 100 parishes to assign.');
        }
        $parishIds = [];
        foreach ($rawIds as $rawId) {
            if (! is_scalar($rawId) || preg_match('/^[1-9][0-9]*$/D', (string) $rawId) !== 1) {
                self::fail('The selected parish list is invalid. Select the parishes again.');
            }
            $parishIds[] = (int) $rawId;
        }
        $parishIds = array_values(array_unique($parishIds));
        $deaneryId = absint($this->postText('deanery_id'));
        if ($deaneryId > 0 && $this->deaneries->findById($deaneryId) === null) {
            self::fail('Choose a deanery from the list.');
        }
        foreach ($parishIds as $parishId) {
            if ($this->parishes->findById($parishId) === null) {
                self::fail('One of the selected parishes could not be found. Select them again.');
            }
        }
        $this->parishes->updateDeaneryForParishes($parishIds, $deaneryId > 0 ? $deaneryId : null, self::utcTimestamp($this->clock));
        $this->redirect(['bulk_assigned' => count($parishIds)]);
    }

    public function handleVenueAction(): void
    {
        $this->requireCapability();
        $parishId = absint($this->postText('parish_id'));
        $venueId = absint($this->postText('venue_id'));
        $action = sanitize_key($this->postText('venue_action'));
        if (! in_array($action, ['save', 'deactivate', 'reactivate'], true)) {
            self::fail('Choose a valid venue action.');
        }
        check_admin_referer(self::nonce('venue', $action, $parishId, $venueId));
        $this->existingParish($parishId);
        try {
            match ($action) {
                'save' => $this->venueService->save($parishId, $venueId, [
                    'name' => sanitize_text_field($this->postText('name')),
                    'aliases' => sanitize_textarea_field($this->postText('aliases')),
                    'address' => sanitize_textarea_field($this->postText('address')),
                    'suburb' => sanitize_text_field($this->postText('suburb')),
                    'latitude' => sanitize_text_field($this->postText('latitude')),
                    'longitude' => sanitize_text_field($this->postText('longitude')),
                    'is_default' => $this->postText('is_default') === '1' ? '1' : '0',
                ]),
                'deactivate' => $this->venueService->deactivate($parishId, $venueId),
                'reactivate' => $this->venueService->reactivate($parishId, $venueId),
            };
        } catch (DomainException | InvalidArgumentException $failure) {
            wp_die(esc_html($failure->getMessage()), esc_html__('Venue update failed', 'adct-parish-intake'), ['response' => 400]);
        }
        $this->redirect(['action' => 'edit', 'id' => $parishId, 'tab' => 'venues', 'venue_saved' => 1]);
    }

    public function handleVenueBackfill(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_venue_backfill');
        $this->redirect(['venues_seeded' => $this->import->ensureVenues()]);
    }

    public function handleContactAction(): void
    {
        $this->requireCapability();
        $parishId = absint($this->postText('parish_id'));
        $contactId = absint($this->postText('contact_id'));
        $action = sanitize_key($this->postText('contact_action'));
        if (! in_array($action, ['save', 'remove', 'verify', 'block', 'unblock', 'invite', 'signout'], true)) {
            self::fail('Choose a valid contact action.');
        }
        check_admin_referer(self::nonce('parish_contact', $action, $parishId, $contactId));
        $this->existingParish($parishId);
        $auditDetails = [];
        try {
            if (in_array($action, ['invite', 'signout'], true)) {
                // ADR 0029: the link is re-read here, never trusted from the form.
                $link = $this->contacts->findLink($contactId, $parishId);
                if ($link === null || $this->accounts === null) {
                    wp_die(esc_html__('The parish contact link could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
                }
                $email = EmailAddress::normalize((string) ($link['email'] ?? ''));
                if ($action === 'invite' && ($link['trust'] ?? null) !== SenderTrust::VERIFIED) {
                    throw new DomainException('Only a verified contact can be invited to My events. Verify the address first.');
                }
                $auditDetails = $action === 'invite'
                    ? $this->accounts->invite($email, (string) ($link['display_name'] ?? ''))
                    : $this->accounts->signOutEverywhere($email);
                $audit = $action === 'invite' ? AuditAction::CONTACT_INVITED : AuditAction::CONTACT_SIGNED_OUT;
            } elseif ($action === 'save') {
                $email = $this->postText('email');
                $details = [sanitize_text_field($this->postText('display_name')), sanitize_text_field($this->postText('role_label')), $this->postText('receives_reminders') === '1'];
                $contactId > 0
                    ? $this->contactService->updateLink($contactId, $parishId, $email, ...$details)
                    : $this->contactService->link($parishId, $email, ...$details);
                $audit = $contactId > 0 ? AuditAction::CONTACT_EDITED : AuditAction::CONTACT_LINKED;
            } else {
                $link = $this->contacts->findLink($contactId, $parishId);
                if ($link === null && $action !== 'remove') {
                    wp_die(esc_html__('The parish contact link could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
                }
                $email = $link === null ? '' : EmailAddress::normalize((string) ($link['email'] ?? ''));
                match ($action) {
                    'remove' => $this->contactService->removeLink($contactId, $parishId),
                    'verify' => $this->contactService->verify($email),
                    'block' => $this->contactService->block($email),
                    'unblock' => $this->contactService->unblock($email),
                };
                $audit = self::CONTACT_AUDIT[$action];
            }
        } catch (DomainException | InvalidArgumentException $failure) {
            wp_die(esc_html($failure->getMessage()), esc_html__('Contact update failed', 'adct-parish-intake'), ['response' => 400]);
        }
        $this->contactService->record($audit, $email, $parishId, $contactId > 0 ? $contactId : null, $auditDetails);
        $this->redirect(['action' => 'edit', 'id' => $parishId, 'contact_saved' => $action === 'invite' ? 'invited' : ($action === 'signout' ? 'signed_out' : 1)]);
    }

    public function handleImportPreview(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_directory_import_preview', 'adct_pi_directory_import_nonce');
        $type = sanitize_key($this->postText('import_type'));
        if (! in_array($type, self::IMPORT_TYPES, true)) {
            self::fail('Choose a valid CSV import type.');
        }
        $file = $_FILES['csv_file'] ?? null;
        if (! is_array($file) || ! isset($file['error'], $file['tmp_name']) || (! is_int($file['error']) && ! (is_string($file['error']) && ctype_digit($file['error'])))) {
            self::fail('Choose a CSV file to preview.');
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK || ! is_string($file['tmp_name']) || ! is_uploaded_file($file['tmp_name'])) {
            self::fail('The CSV upload could not be read. Please choose the file again.');
        }
        $size = filesize($file['tmp_name']);
        if ($size === false || $size > self::MAXIMUM_UPLOAD_BYTES) {
            wp_die(esc_html__('CSV files must be no larger than 1 MB.', 'adct-parish-intake'), '', ['response' => 413]);
        }
        $csv = file_get_contents($file['tmp_name']);
        if (! is_string($csv)) {
            self::fail('The CSV upload could not be read. Please choose the file again.');
        }
        $userId = get_current_user_id();
        $importId = hash('sha256', $userId . ':' . $this->postText('adct_pi_directory_import_nonce') . ':' . wp_generate_uuid4());
        $stored = ['user_id' => $userId, 'type' => $type, 'csv' => $csv, 'plan' => $this->preview($type, $csv)];
        if (! set_transient(self::IMPORT_TRANSIENT_PREFIX . $importId, $stored, self::IMPORT_PREVIEW_TTL)) {
            wp_die(esc_html__('The CSV preview could not be saved. Please upload it again.', 'adct-parish-intake'), '', ['response' => 500]);
        }
        $this->redirect(['import_preview' => $importId]);
    }

    public function handleImportConfirm(): void
    {
        $this->requireCapability();
        $importId = sanitize_text_field($this->postText('import_id'));
        if (preg_match('/^[a-f0-9]{64}$/D', $importId) !== 1) {
            self::fail('The CSV preview has expired. Upload the file again.');
        }
        check_admin_referer('adct_pi_directory_import_confirm_' . $importId, 'adct_pi_directory_import_confirm_nonce');
        $stored = $this->storedImport($importId);
        if ($stored === null || ! is_string($stored['csv'] ?? null)) {
            self::fail('The CSV preview has expired. Upload the file again.');
        }
        $type = (string) $stored['type'];
        $plan = $this->preview($type, $stored['csv']);
        if (! $plan->canImport()) {
            set_transient(self::IMPORT_TRANSIENT_PREFIX . $importId, ['plan' => $plan] + $stored, self::IMPORT_PREVIEW_TTL);
            $this->redirect(['import_preview' => $importId, 'import_error' => 1]);
        }
        $plan = $type === 'parishes' ? $this->import->importParishes($stored['csv']) : $this->import->importDeaneries($stored['csv']);
        delete_transient(self::IMPORT_TRANSIENT_PREFIX . $importId);
        $counts = $plan->counts();
        $this->redirect([
            'imported' => 1,
            'import_type' => $type,
            'created' => $counts[ImportRow::CREATE],
            'updated' => $counts[ImportRow::UPDATE],
            'unchanged' => $counts[ImportRow::UNCHANGED],
        ]);
    }

    public function handleExport(): void
    {
        $this->requireCapability();
        check_admin_referer('adct_pi_directory_export');
        $template = $this->getText('template') === '1';
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . ($template ? 'parishes-template.csv' : 'parishes.csv') . '"');
        header('X-Content-Type-Options: nosniff');
        $stream = fopen('php://output', 'wb');
        if (! is_resource($stream)) {
            wp_die(esc_html__('The CSV export could not be started.', 'adct-parish-intake'), '', ['response' => 500]);
        }
        foreach ([ParishCsvImporter::HEADERS, ...array_map(self::exportRow(...), $template ? [] : $this->parishes->findAllForImport())] as $line) {
            if (fputcsv($stream, $line, ',', '"', '') === false) {
                wp_die(esc_html__('The CSV export could not be written.', 'adct-parish-intake'), '', ['response' => 500]);
            }
        }
        fclose($stream);
        exit;
    }

    /**
     * A parish row in ParishCsvImporter::HEADERS order, every cell guarded against spreadsheet formula injection.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    public static function exportRow(array $record): array
    {
        $parentSlug = $record['parent_slug'] ?? null;
        $values = [
            'kind' => (string) ($record['kind'] ?? ''),
            'is_mother_parish' => $parentSlug !== null ? 'no' : '',
            'parent_slug' => $parentSlug ?? '',
            'reminders_enabled' => (int) ($record['reminders_enabled'] ?? 1) === 1 ? 'yes' : 'no',
            'status' => $record['status'] ?? 'active',
        ] + $record;

        return array_map(
            static fn (string $header): string => CsvFormulaGuard::protect((string) ($values[$header] ?? ''), $header === 'phone'),
            ParishCsvImporter::HEADERS
        );
    }

    private function renderList(): void
    {
        $deaneries = $this->deaneries->findAll();
        $filters = [
            'search' => sanitize_text_field($this->getText('search')),
            'kind' => sanitize_key($this->getText('kind')),
            'deanery_id' => absint($this->getText('deanery_id')),
            'status' => sanitize_key($this->getText('status')),
        ];
        $page = $this->queryPage();
        $total = $this->parishes->countForDirectory($filters);
        $rows = $this->parishes->findForDirectory($filters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Parishes</h1>
            <a class="page-title-action" href="<?php echo esc_url($this->pageUrl(['action' => 'add'])); ?>">Add parish</a>
            <hr class="wp-header-end" />
            <?php $this->renderNotices(); ?>
            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>" />
                <p class="search-box">
                    <label class="screen-reader-text" for="parish-search">Search parishes</label>
                    <input type="search" id="parish-search" name="search" value="<?php echo esc_attr($filters['search']); ?>" />
                    <input type="submit" class="button" value="Search parishes" />
                </p>
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <label class="screen-reader-text" for="parish-kind-filter">Filter by kind</label>
                        <?php self::select('parish-kind-filter', 'kind', ['' => 'All kinds'] + self::kinds(), $filters['kind']); ?>
                        <label class="screen-reader-text" for="parish-deanery-filter">Filter by deanery</label>
                        <?php self::select('parish-deanery-filter', 'deanery_id', ['0' => 'All deaneries'] + array_column($deaneries, 'name', 'id'), (string) $filters['deanery_id']); ?>
                        <label class="screen-reader-text" for="parish-status-filter">Filter by status</label>
                        <?php self::select('parish-status-filter', 'status', ['' => 'All statuses', 'active' => 'Active', 'inactive' => 'Inactive'], $filters['status']); ?>
                        <button type="submit" class="button">Filter</button>
                    </div>
                    <br class="clear" />
                </div>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="adct_pi_bulk_assign_parishes" />
                <?php wp_nonce_field('adct_pi_bulk_assign_parishes', 'bulk_assign_nonce'); ?>
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <label for="parish-bulk-deanery">Assign selected parishes to</label>
                        <?php
                        $targets = ['0' => 'No deanery (reviewers only)'];
                        foreach ($deaneries as $deanery) {
                            $targets[(string) $deanery['id']] = (string) $deanery['name'] . ((string) ($deanery['status'] ?? 'active') === 'inactive' ? ' (inactive)' : '');
                        }
                        self::select('parish-bulk-deanery', 'deanery_id', $targets, '');
                        ?>
                        <button class="button" type="submit">Assign to selected parishes</button>
                    </div>
                    <br class="clear" />
                </div>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th scope="col"><span class="screen-reader-text">Select parish</span></th>
                            <th scope="col">Name</th><th scope="col">Kind</th><th scope="col">Deanery / approval route</th><th scope="col">Area / suburb</th><th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows === []) : ?>
                            <tr><td colspan="6">No parishes match these filters.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $row) : ?>
                            <?php $route = $this->routes->forParish((int) $row['id']); ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="parish_ids[]" value="<?php echo esc_attr((string) $row['id']); ?>" aria-label="<?php echo esc_attr('Select ' . (string) $row['name']); ?>" />
                                </th>
                                <td>
                                    <strong><a href="<?php echo esc_url($this->pageUrl(['action' => 'edit', 'id' => (int) $row['id']])); ?>"><?php echo esc_html((string) $row['name']); ?></a></strong>
                                    <br /><code><?php echo esc_html((string) $row['slug']); ?></code>
                                </td>
                                <td><?php echo esc_html(self::label((string) $row['kind'])); ?></td>
                                <td>
                                    <?php if ($route->reviewersOnly) : ?>
                                        <strong>Reviewers only</strong><br /><span class="description"><?php echo esc_html(self::routeReason($route)); ?></span>
                                    <?php else : ?>
                                        <?php echo esc_html((string) ($row['deanery_name'] ?? '')); ?>
                                        <br /><span class="description"><?php echo esc_html(count($route->approvers) . ' active approver(s) plus reviewers'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html(implode(' / ', array_filter([(string) ($row['area'] ?? ''), (string) ($row['suburb'] ?? '')], static fn (string $value): bool => $value !== ''))); ?></td>
                                <td><?php echo esc_html(self::label((string) $row['status'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
            <?php $this->renderPageLinks($filters, $page, $total, self::PAGE_SIZE); ?>
            <hr />
            <h2>Import and export</h2>
            <p>Upload a CSV to see a preview first. Imports match rows by slug, update matching records, and never delete records. Import deaneries before parishes.</p>
            <p>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=adct_pi_directory_export'), 'adct_pi_directory_export')); ?>">Export parishes CSV</a>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(add_query_arg('template', '1', admin_url('admin-post.php?action=adct_pi_directory_export')), 'adct_pi_directory_export')); ?>">Download CSV template</a>
            </p>
            <?php foreach (['deaneries' => 'Preview deaneries CSV', 'parishes' => 'Preview parish CSV'] as $type => $button) : ?>
                <h3><?php echo $type === 'parishes' ? 'Import parishes' : 'Import deaneries'; ?></h3>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('adct_pi_directory_import_preview', 'adct_pi_directory_import_nonce'); ?>
                    <input type="hidden" name="action" value="adct_pi_directory_import_preview" />
                    <input type="hidden" name="import_type" value="<?php echo esc_attr($type); ?>" />
                    <label class="screen-reader-text" for="<?php echo esc_attr($type); ?>-csv">Choose a CSV file</label>
                    <input id="<?php echo esc_attr($type); ?>-csv" name="csv_file" type="file" accept=".csv,text/csv" required />
                    <?php submit_button($button, 'secondary', 'submit', false); ?>
                </form>
            <?php endforeach; ?>
            <p class="description">CSV files are limited to 1 MB and 2,000 data rows. The upload is kept in a short-lived admin transient only until you confirm or the preview expires.</p>
            <hr />
            <h3>Set up venue records</h3>
            <p>Parish imports create missing default venues and linked venues for outstations and mass centres. Use this repeatable action to backfill existing directory rows; it does not duplicate existing imported venues. Generated default venues are provisional and should be checked.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="adct_pi_venue_backfill" />
                <?php wp_nonce_field('adct_pi_venue_backfill'); ?>
                <?php submit_button('Create missing venue records', 'secondary', 'submit', false); ?>
            </form>
            <?php $this->renderImportPreview(); ?>
        </div>
        <?php
    }

    /** @param array<string, mixed>|null $record */
    private function renderForm(?array $record): void
    {
        $id = (int) ($record['id'] ?? 0);
        $parents = ['0' => 'No parent'];
        foreach ($this->parishes->findAllForImport() as $parish) {
            if ((int) $parish['id'] !== $id) {
                $parents[(string) $parish['id']] = (string) $parish['name'];
            }
        }
        $map = self::mapLink($record ?? []);
        $value = static fn (string $field, string $default = ''): string => (string) ($record[$field] ?? $default);
        ?>
        <div class="wrap">
            <h1><?php echo $record === null ? 'Add parish' : 'Edit parish'; ?></h1>
            <p><a href="<?php echo esc_url($this->pageUrl()); ?>">&larr; Back to parishes</a></p>
            <?php
            if ($record !== null) {
                $this->renderTabs($id, 'details');
            }
            $this->renderRouteStatus($record === null ? null : $id);
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('adct_pi_save_parish', 'adct_pi_save_parish_nonce'); ?>
                <input type="hidden" name="action" value="adct_pi_save_parish" />
                <input type="hidden" name="parish_id" value="<?php echo esc_attr((string) $id); ?>" />
                <table class="form-table" role="presentation">
                    <?php
                    self::row('parish-name', 'Name', self::input('parish-name', 'name', $value('name'), 'class="regular-text" type="text" required'));
                    self::row('parish-slug', 'Slug', self::input('parish-slug', 'slug', $value('slug'), 'class="regular-text" type="text" required'));
                    self::row('parish-kind', 'Kind', self::capture(fn () => self::select('parish-kind', 'kind', self::kinds(), $value('kind', 'parish'), true)));
                    self::row('parish-area', 'Area', self::input('parish-area', 'area', $value('area'), 'class="regular-text" type="text"'));
                    self::row('parish-church', 'Church', self::input('parish-church', 'church', $value('church'), 'class="regular-text" type="text"'));
                    self::row('parish-deanery', 'Deanery', self::capture(fn () => self::select('parish-deanery', 'deanery_id', ['0' => 'No deanery'] + array_column($this->deaneries->findAll(), 'name', 'id'), (string) (int) ($record['deanery_id'] ?? 0))));
                    self::row('parish-parent', 'Parent parish', self::capture(fn () => self::select('parish-parent', 'parent_parish_id', $parents, (string) (int) ($record['parent_parish_id'] ?? 0))));
                    self::row('parish-address', 'Address', '<textarea id="parish-address" class="large-text" rows="3" name="address">' . esc_textarea($value('address')) . '</textarea>');
                    self::row('parish-suburb', 'Suburb', self::input('parish-suburb', 'suburb', $value('suburb'), 'class="regular-text" type="text"'));
                    self::row('parish-latitude', 'Latitude', self::input('parish-latitude', 'latitude', $value('latitude'), 'type="number" step="any" min="-90" max="90"'));
                    self::row('parish-longitude', 'Longitude', self::input('parish-longitude', 'longitude', $value('longitude'), 'type="number" step="any" min="-180" max="180"'));
                    self::row('', 'Map helper', '<a href="' . esc_url($map['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($map['label']) . '</a><p class="description">Copy the coordinates from the map and paste them into the fields above.</p>');
                    self::row('parish-website', 'Website', self::input('parish-website', 'website', $value('website'), 'class="regular-text" type="url"'));
                    self::row('parish-phone', 'Phone', self::input('parish-phone', 'phone', $value('phone'), 'class="regular-text" type="tel"'));
                    self::row('parish-cadence', 'Expected cadence (days)', self::input('parish-cadence', 'expected_cadence_days', $value('expected_cadence_days'), 'type="number" min="0" max="65535" step="1"') . '<p class="description">How often we expect to hear from this parish. Leave blank for the site default (Settings &rarr; Parish reminders); 0 means it is not monitored.</p>');
                    self::row('', 'Reminders', '<label><input name="reminders_enabled" type="checkbox" value="1" ' . checked((int) ($record['reminders_enabled'] ?? 1), 1, false) . ' /> Email this parish\'s opted-in contacts when it is overdue (only while parish reminders are switched on in Settings)</label>');
                    self::row('parish-status', 'Status', self::capture(fn () => self::select('parish-status', 'status', ['active' => 'Active', 'inactive' => 'Inactive'], $value('status', 'active'))));
                    self::row('parish-notes', 'Notes', '<textarea id="parish-notes" class="large-text" rows="4" name="notes">' . esc_textarea($value('notes')) . '</textarea>');
                    ?>
                </table>
                <?php submit_button($record === null ? 'Add parish' : 'Save parish'); ?>
            </form>
            <?php
            if ($record !== null) {
                $this->renderContacts($id);
            }
            ?>
        </div>
        <?php
    }

    private function renderTabs(int $parishId, string $active): void
    {
        echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="Parish edit sections">';
        foreach (self::TABS as $tab => $label) {
            $url = $this->pageUrl(['action' => 'edit', 'id' => $parishId] + ($tab === 'details' ? [] : ['tab' => $tab]));
            echo '<a class="nav-tab ' . ($tab === $active ? 'nav-tab-active' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private function renderRouteStatus(?int $parishId): void
    {
        $route = $parishId === null ? null : $this->routes->forParish($parishId);
        if ($route !== null && ! $route->reviewersOnly) {
            echo '<div class="notice notice-info inline"><p>Approval route: <strong>' . esc_html((string) count($route->approvers))
                . ' active deanery approver(s)</strong> and archdiocese reviewers.</p></div>';

            return;
        }
        $reason = $route === null
            ? 'A new parish has no deanery until one is selected. A parish with no deanery, or no active deanery approver, goes to archdiocese reviewers only.'
            : self::routeReason($route);
        echo '<div class="notice notice-warning inline"><p><strong>Reviewers only.</strong> ' . esc_html($reason) . '</p></div>';
    }

    private function renderVenues(int $parishId): void
    {
        $venues = $this->venues->findForParish($parishId);
        if (isset($_GET['venue_saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Parish venue saved.</p></div>';
        }
        ?>
        <p class="description">
            Keep one active default venue for this parish. Selecting a default clears the flag from its other venues.
            Venues created from the directory are provisional; confirm their names and locations before relying on them.
        </p>
        <?php if ($venues === []) : ?>
            <p>No venues are recorded for this parish yet.</p>
        <?php endif; ?>
        <?php foreach ($venues as $venue) : ?>
            <?php $toggle = $venue->status === Venue::ACTIVE ? 'deactivate' : 'reactivate'; ?>
            <section class="postbox" style="padding: 12px 16px; margin-top: 16px;">
                <h2 class="hndle"><?php echo esc_html($venue->name); ?><?php echo $venue->isDefault ? ' <span class="description">(Default)</span>' : ''; ?></h2>
                <p class="description">
                    Status: <?php echo esc_html(self::label($venue->status)); ?>
                    <?php if ($venue->sourceParishId !== null) : ?>
                        · Imported from linked parish record #<?php echo esc_html((string) $venue->sourceParishId); ?>
                    <?php endif; ?>
                </p>
                <?php $this->renderVenueForm($parishId, $venue); ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php self::hidden(['action' => 'adct_pi_venue_action', 'venue_action' => $toggle, 'parish_id' => $parishId, 'venue_id' => $venue->id]); ?>
                    <?php wp_nonce_field(self::nonce('venue', $toggle, $parishId, $venue->id)); ?>
                    <?php submit_button(ucfirst($toggle) . ' venue', $toggle === 'deactivate' ? 'delete' : 'secondary', 'submit', false); ?>
                </form>
            </section>
        <?php endforeach; ?>
        <hr />
        <h2>Add a venue</h2>
        <p class="description">The first active venue is made the default automatically.</p>
        <?php
        $this->renderVenueForm($parishId, null);
    }

    private function renderVenueForm(int $parishId, ?Venue $venue): void
    {
        $venueId = $venue?->id ?? 0;
        $prefix = 'venue-' . ($venueId > 0 ? (string) $venueId : 'new');
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php self::hidden(['action' => 'adct_pi_venue_action', 'venue_action' => 'save', 'parish_id' => $parishId, 'venue_id' => $venueId]); ?>
            <?php wp_nonce_field(self::nonce('venue', 'save', $parishId, $venueId)); ?>
            <table class="form-table" role="presentation">
                <?php
                self::row($prefix . '-name', 'Name', self::input($prefix . '-name', 'name', $venue?->name ?? '', 'class="regular-text" type="text" maxlength="191" required'));
                self::row($prefix . '-aliases', 'Aliases', '<textarea id="' . esc_attr($prefix) . '-aliases" class="large-text" rows="3" name="aliases">' . esc_textarea(implode("\n", $venue?->aliases ?? []))
                    . '</textarea><p class="description">Enter one alias per line or separate aliases with commas.</p>');
                self::row($prefix . '-address', 'Address', '<textarea id="' . esc_attr($prefix) . '-address" class="large-text" rows="3" name="address">' . esc_textarea($venue?->address ?? '') . '</textarea>');
                self::row($prefix . '-suburb', 'Suburb', self::input($prefix . '-suburb', 'suburb', $venue?->suburb ?? '', 'class="regular-text" type="text"'));
                self::row($prefix . '-latitude', 'Latitude', self::input($prefix . '-latitude', 'latitude', (string) $venue?->latitude, 'type="number" step="any" min="-90" max="90"'));
                self::row($prefix . '-longitude', 'Longitude', self::input($prefix . '-longitude', 'longitude', (string) $venue?->longitude, 'type="number" step="any" min="-180" max="180"'));
                self::row('', 'Default', '<label><input name="is_default" type="checkbox" value="1" ' . checked($venue?->isDefault ?? false, true, false) . ' '
                    . disabled($venue !== null && $venue->status !== Venue::ACTIVE, true, false) . ' /> Use as this parish\'s default venue</label>');
                ?>
            </table>
            <?php submit_button($venue === null ? 'Add venue' : 'Save venue', 'primary', 'submit', false); ?>
        </form>
        <?php
    }

    /**
     * Everything recorded about this parish's contacts (issue #58). No audit rows have subject type `parish`; what
     * can be audited about a parish is the people and addresses attached to it, which under POPIA is what has to be
     * traceable. One indexed read per contact; the screen's own capability is the gate, since the tab shows only
     * what the contacts section of the same screen already shows.
     */
    private function renderActivity(int $parishId): void
    {
        $contactIds = array_map(static fn (array $contact): int => (int) ($contact['id'] ?? 0), $this->contacts->findForParish($parishId));
        echo '<p class="description">Who verified, blocked, edited or linked each email address on this parish\'s contact list, and when. Kept for 24 months and then deleted.</p>';
        if ($this->auditPanel === null) {
            echo '<p>The audit trail could not be read.</p>';

            return;
        }
        $this->auditPanel->renderMany(AuditSubjectType::PARISH_CONTACT, $contactIds, 'Contact activity');
    }

    private function renderContacts(int $parishId): void
    {
        $contacts = $this->contacts->findForParish($parishId);
        ?>
        <hr />
        <h2>Contacts</h2>
        <p>Sender trust applies to the email address across every parish link. A verified sender still needs a dean or archdiocese reviewer to approve each new event.</p>
        <?php if (isset($_GET['contact_saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p><?php echo esc_html([
                'invited' => 'Invitation queued: the contact will get a sign-in link for My events that lasts 72 hours.',
                'signed_out' => 'The contact was signed out of My events everywhere, and their unused sign-in links were cancelled.',
            ][$this->getText('contact_saved')] ?? 'Parish contact updated.'); ?></p></div>
        <?php endif; ?>
        <?php if ($contacts === []) : ?>
            <p>No contacts are linked to this parish yet.</p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th scope="col">Email and details</th><th scope="col">Trust</th><th scope="col">Last heard from</th><th scope="col">My events</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                    <?php foreach ($contacts as $contact) : ?>
                        <?php
                        $contactId = (int) ($contact['id'] ?? 0);
                        $trust = (string) ($contact['trust'] ?? SenderTrust::UNKNOWN);
                        ?>
                        <tr>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <?php self::hidden(['action' => 'adct_pi_parish_contact', 'contact_action' => 'save', 'parish_id' => $parishId, 'contact_id' => $contactId]); ?>
                                    <?php wp_nonce_field(self::nonce('parish_contact', 'save', $parishId, $contactId)); ?>
                                    <label class="screen-reader-text" for="contact-email-<?php echo esc_attr((string) $contactId); ?>">Email address</label>
                                    <?php echo self::input('contact-email-' . $contactId, 'email', (string) ($contact['email'] ?? ''), 'class="regular-text" type="email" maxlength="191" required'); ?>
                                    <p>
                                        <label>Display name <?php echo self::input('', 'display_name', (string) ($contact['display_name'] ?? ''), 'class="regular-text" type="text" maxlength="191"'); ?></label>
                                        <label>Role <?php echo self::input('', 'role_label', (string) ($contact['role_label'] ?? ''), 'class="regular-text" type="text" maxlength="191"'); ?></label>
                                    </p>
                                    <label><input name="receives_reminders" type="checkbox" value="1" <?php checked((int) ($contact['receives_reminders'] ?? 0), 1); ?> /> Receives reminders</label>
                                    <p><button class="button button-secondary" type="submit">Save contact</button></p>
                                </form>
                            </td>
                            <td><?php echo esc_html(self::label($trust)); ?></td>
                            <td><?php echo esc_html(self::heardFrom((string) ($contact['last_seen_at'] ?? ''))); ?></td>
                            <td><?php $this->renderAccount((string) ($contact['email'] ?? ''), $trust, $parishId, $contactId); ?></td>
                            <td>
                                <?php
                                if ($trust === SenderTrust::BLOCKED) {
                                    $this->renderContactAction('unblock', $parishId, $contactId, 'Unblock address');
                                } else {
                                    if ($trust !== SenderTrust::VERIFIED) {
                                        $this->renderContactAction('verify', $parishId, $contactId, 'Verify address');
                                    }
                                    $this->renderContactAction('block', $parishId, $contactId, 'Block address');
                                }
                                $this->renderContactAction('remove', $parishId, $contactId, 'Remove parish link', 'delete');
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <h3>Add a contact</h3>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php self::hidden(['action' => 'adct_pi_parish_contact', 'contact_action' => 'save', 'parish_id' => $parishId, 'contact_id' => 0]); ?>
            <?php wp_nonce_field(self::nonce('parish_contact', 'save', $parishId, 0)); ?>
            <p><label for="new-contact-email">Email address</label><br /><?php echo self::input('new-contact-email', 'email', '', 'class="regular-text" type="email" maxlength="191" required'); ?></p>
            <p><label for="new-contact-name">Display name</label><br /><?php echo self::input('new-contact-name', 'display_name', '', 'class="regular-text" type="text" maxlength="191"'); ?></p>
            <p><label for="new-contact-role">Role</label><br /><?php echo self::input('new-contact-role', 'role_label', '', 'class="regular-text" type="text" maxlength="191"'); ?></p>
            <p><label><input name="receives_reminders" type="checkbox" value="1" /> Receives reminders (an explicit opt-in)</label></p>
            <?php submit_button('Add contact', 'secondary'); ?>
        </form>
        <?php
    }

    /** ADR 0030: a contact's last message or My events submission, as a Johannesburg date. */
    private static function heardFrom(string $utc): string
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));

        return $time === false ? 'Never' : $time->setTimezone(new \DateTimeZone('Africa/Johannesburg'))->format('Y-m-d');
    }

    /** ADR 0029: the contact's My events account and the invite / log-out buttons that fit it. */
    private function renderAccount(string $email, string $trust, int $parishId, int $contactId): void
    {
        $status = $this->accounts?->status(EmailAddress::normalize($email));
        if ($status === PortalAccounts::PORTAL) {
            echo '<p>Has an account.</p>';
            $this->renderContactAction('invite', $parishId, $contactId, 'Send a new invitation');
            $this->renderContactAction('signout', $parishId, $contactId, 'Log out everywhere');
        } elseif ($status === PortalAccounts::OTHER) {
            echo '<p>' . esc_html('This address has a staff WordPress account, so it cannot use My events.') . '</p>';
        } elseif ($status === PortalAccounts::NONE && $trust === SenderTrust::VERIFIED) {
            $this->renderContactAction('invite', $parishId, $contactId, 'Invite to My events');
        } elseif ($status === PortalAccounts::NONE) {
            echo '<p>' . esc_html('Verify the address before inviting it.') . '</p>';
        }
    }

    private function renderContactAction(string $action, int $parishId, int $contactId, string $label, string $class = 'secondary'): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden(['action' => 'adct_pi_parish_contact', 'contact_action' => $action, 'parish_id' => $parishId, 'contact_id' => $contactId]);
        wp_nonce_field(self::nonce('parish_contact', $action, $parishId, $contactId));
        echo '<button class="button button-' . esc_attr($class) . '" type="submit">' . esc_html($label) . '</button></form>';
    }

    private function renderImportPreview(): void
    {
        $importId = sanitize_text_field($this->getText('import_preview'));
        if (preg_match('/^[a-f0-9]{64}$/D', $importId) !== 1) {
            return;
        }
        $stored = $this->storedImport($importId);
        if ($stored === null || ! ($stored['plan'] ?? null) instanceof ImportPlan) {
            echo '<div class="notice notice-warning"><p>This CSV preview has expired. Upload the file again.</p></div>';

            return;
        }
        $plan = $stored['plan'];
        $parishes = $stored['type'] === 'parishes';
        $counts = $plan->counts();
        ?>
        <hr />
        <h2><?php echo $parishes ? 'Parish import preview' : 'Deanery import preview'; ?></h2>
        <?php if (isset($_GET['import_error'])) : ?>
            <div class="notice notice-error"><p>The directory changed after preview. Review the latest validation results before importing.</p></div>
        <?php endif; ?>
        <?php if ($plan->fileErrors !== []) : ?>
            <div class="notice notice-error">
                <p><strong>Fix the CSV file before importing:</strong></p>
                <ul><?php foreach ($plan->fileErrors as $error) : ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <p>
            Creates: <strong><?php echo esc_html((string) $counts[ImportRow::CREATE]); ?></strong> |
            Updates: <strong><?php echo esc_html((string) $counts[ImportRow::UPDATE]); ?></strong> |
            Unchanged: <strong><?php echo esc_html((string) $counts[ImportRow::UNCHANGED]); ?></strong> |
            Errors: <strong><?php echo esc_html((string) $counts['errors']); ?></strong>
        </p>
        <table class="widefat striped">
            <thead><tr><th scope="col">CSV row</th><th scope="col">Action</th><th scope="col">Name</th><th scope="col">Slug</th><th scope="col">References</th><th scope="col">Errors</th></tr></thead>
            <tbody>
                <?php foreach ($plan->rows as $row) : ?>
                    <?php $references = $parishes ? ['deanery_slug', 'parent_slug'] : ['dean_name', 'vice_dean_name', 'secretary_name']; ?>
                    <tr>
                        <td><?php echo esc_html((string) $row->rowNumber); ?></td>
                        <td><?php echo esc_html(self::label($row->action)); ?></td>
                        <td><?php echo esc_html((string) ($row->values['name'] ?? '')); ?></td>
                        <td><code><?php echo esc_html((string) ($row->values['slug'] ?? '')); ?></code></td>
                        <td><?php echo esc_html(implode(' / ', array_filter(array_map(static fn (string $key): string => (string) ($row->values[$key] ?? ''), $references), static fn (string $value): bool => $value !== ''))); ?></td>
                        <td><?php echo esc_html(implode(' ', $row->errors)); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($plan->rows === []) : ?>
                    <tr><td colspan="6">No data rows were found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if ($plan->canImport()) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('adct_pi_directory_import_confirm_' . $importId, 'adct_pi_directory_import_confirm_nonce'); ?>
                <input type="hidden" name="action" value="adct_pi_directory_import_confirm" />
                <input type="hidden" name="import_id" value="<?php echo esc_attr($importId); ?>" />
                <?php submit_button('Confirm import', 'primary'); ?>
            </form>
        <?php else : ?>
            <p>There are validation errors. Fix the CSV and upload it again; no rows have been imported.</p>
        <?php endif; ?>
        <?php
    }

    private function renderNotices(): void
    {
        $notices = [];
        if (isset($_GET['saved'])) {
            $notices[] = 'Parish details saved.';
        }
        if (isset($_GET['bulk_assigned'])) {
            $notices[] = absint($this->getText('bulk_assigned')) . ' selected parish record(s) assigned.';
        }
        if (isset($_GET['venues_seeded'])) {
            $notices[] = absint($this->getText('venues_seeded')) . ' venue record(s) created or default assignment(s) repaired. Generated default venues are provisional; check their names and locations.';
        }
        if (isset($_GET['imported'])) {
            $type = sanitize_key($this->getText('import_type'));
            $notices[] = ($type === 'deaneries' ? 'Deanery' : 'Parish') . ' import complete: ' . absint($this->getText('created')) . ' created, '
                . absint($this->getText('updated')) . ' updated, ' . absint($this->getText('unchanged')) . ' unchanged.'
                . ($type === 'parishes' ? ' Missing default and linked outstation venues were also set up. Review provisional defaults on the Venues tabs.' : '');
        }
        foreach ($notices as $notice) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notice) . '</p></div>';
        }
    }

    /**
     * OpenStreetMap at valid coordinates, else a Google Maps search for the address, else plain Google Maps.
     *
     * @param array<string, mixed> $record
     * @return array{url: string, label: string}
     */
    public static function mapLink(array $record): array
    {
        $latitude = $record['latitude'] ?? null;
        $longitude = $record['longitude'] ?? null;
        if (is_numeric($latitude) && is_numeric($longitude) && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180) {
            return ['url' => add_query_arg(['mlat' => (string) $latitude, 'mlon' => (string) $longitude], 'https://www.openstreetmap.org/'), 'label' => 'Find on OpenStreetMap'];
        }
        $search = trim(trim((string) ($record['address'] ?? '')) . ' ' . trim((string) ($record['suburb'] ?? '')));

        return $search === ''
            ? ['url' => 'https://www.google.com/maps/', 'label' => 'Find on Google Maps']
            : ['url' => add_query_arg(['api' => '1', 'query' => $search], 'https://www.google.com/maps/search/'), 'label' => 'Find address on Google Maps'];
    }

    /** @return array<string, mixed>|null the current user's stored import preview */
    private function storedImport(string $importId): ?array
    {
        $stored = get_transient(self::IMPORT_TRANSIENT_PREFIX . $importId);

        return is_array($stored) && (int) ($stored['user_id'] ?? 0) === get_current_user_id() && in_array($stored['type'] ?? '', self::IMPORT_TYPES, true)
            ? $stored
            : null;
    }

    private function preview(string $type, string $csv): ImportPlan
    {
        return $type === 'parishes' ? $this->import->previewParishes($csv) : $this->import->previewDeaneries($csv);
    }

    private function existingParish(int $parishId): void
    {
        if ($parishId < 1 || $this->parishes->findWithRelations($parishId) === null) {
            self::notFound();
        }
    }

    private static function routeReason(ApprovalRoute $route): string
    {
        return match ($route->reason) {
            ApprovalRoute::REASON_NO_DEANERY => 'No deanery is assigned to this parish.',
            ApprovalRoute::REASON_NO_ACTIVE_APPROVER => 'The assigned deanery has no active approver.',
            ApprovalRoute::REASON_DEANERY_INACTIVE => 'The assigned deanery is inactive.',
            default => 'No active deanery approver is available.',
        };
    }

    /** @return array<string, string> */
    private static function kinds(): array
    {
        return array_combine(ParishDataValidator::KINDS, array_map(self::label(...), ParishDataValidator::KINDS));
    }

    private static function nonce(string $object, string $action, int $parishId, int $id): string
    {
        return 'adct_pi_' . $object . '_' . $action . '_' . $parishId . '_' . $id;
    }

    /** @param array<string, string|int> $fields */
    private static function hidden(array $fields): void
    {
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '" />';
        }
    }

    private static function input(string $id, string $name, string $value, string $attributes): string
    {
        return '<input' . ($id === '' ? '' : ' id="' . esc_attr($id) . '"') . ' ' . $attributes . ' name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" />';
    }

    /** @param array<int|string, mixed> $options */
    private static function select(string $id, string $name, array $options, string $current, bool $required = false): void
    {
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . ($required ? ' required' : '') . '>';
        foreach ($options as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '" ' . selected($current, (string) $value, false) . '>' . esc_html((string) $label) . '</option>';
        }
        echo '</select>';
    }

    private static function row(string $for, string $label, string $control): void
    {
        echo '<tr><th scope="row">' . ($for === '' ? esc_html($label) : '<label for="' . esc_attr($for) . '">' . esc_html($label) . '</label>') . '</th><td>' . $control . '</td></tr>';
    }

    private static function capture(\Closure $render): string
    {
        ob_start();
        $render();

        return (string) ob_get_clean();
    }

    private static function notFound(): never
    {
        wp_die(esc_html__('The parish could not be found.', 'adct-parish-intake'), '', ['response' => 404]);
        exit;
    }

    private static function fail(string $message): never
    {
        wp_die(esc_html__($message, 'adct-parish-intake'), '', ['response' => 400]);
        exit;
    }
}
