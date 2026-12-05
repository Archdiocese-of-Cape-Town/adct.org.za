<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\WordPress\Admin;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResult;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResults;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRegistryService;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Settings\Secrets;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\Intake\InboundMessageRepository;
use ADCT\ParishIntake\Intake\MailboxConnectionTestResult;
use ADCT\ParishIntake\Intake\MailboxConnectionTestService;
use ADCT\ParishIntake\Intake\MailboxConnectionTestStatus;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\MailboxSettingsValidator;
use ADCT\ParishIntake\WordPress\Database\Repository\SourceRepository;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class MailboxesPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-mailboxes';
    protected const CAPABILITY = Capabilities::MANAGE_SETTINGS;
    protected const DENIED = 'You do not have permission to manage mailboxes.';

    public function __construct(
        private MailboxRepository $mailboxes,
        private InboundMessageRepository $inboundMessages,
        private SourceRepository $sources,
        private SourceRegistryService $sourceRegistry,
        private MailboxSettingsValidator $validator,
        private MailboxConnectionTestService $connectionTest,
        private Secrets $secrets,
        private ClockInterface $clock
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page(
            'adct-parish-intake',
            'Mailboxes',
            'Mailboxes',
            Capabilities::MANAGE_SETTINGS,
            self::PAGE_SLUG,
            [$this, 'renderPage']
        );
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        $action = sanitize_key($this->getText('action'));

        if ($action === 'add') {
            $this->renderForm(null);

            return;
        }

        if ($action === 'edit') {
            $settings = $this->mailboxes->findMailboxById(absint($this->getText('id')));

            if ($settings === null) {
                wp_die(esc_html__('The mailbox could not be found.', 'adct-parish-intake'), '', [
                    'response' => 404,
                ]);
            }

            $this->renderForm($settings);

            return;
        }

        $mailboxes = $this->mailboxes->findAllMailboxes();
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Mailboxes</h1>
            <a class="page-title-action" href="<?php echo esc_url($this->pageUrl(['action' => 'add'])); ?>">Add mailbox</a>
            <hr class="wp-header-end" />

            <?php if (isset($_GET['saved'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Mailbox settings saved.</p></div>
            <?php endif; ?>

            <p>Each active mailbox is polled in bounded batches. Successfully stored messages move to the Processed folder; oversized messages move to Too large; a message that cannot be read after <?php echo esc_html((string) MailboxPollingJob::MAX_MESSAGE_ATTEMPTS); ?> attempts moves to <?php echo esc_html(MailboxPollingJob::FAILED_FOLDER); ?>. Skipped messages and attachments are listed below.</p>

            <table class="widefat striped">
                <thead>
                    <tr>
                        <th scope="col">Mailbox</th>
                        <th scope="col">Server</th>
                        <th scope="col">Folders</th>
                        <th scope="col">Status and health</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($mailboxes === []) : ?>
                        <tr><td colspan="5">No mailboxes have been configured.</td></tr>
                    <?php else : ?>
                        <?php foreach ($mailboxes as $settings) : ?>
                            <?php $this->renderMailboxRow($settings); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function handleSaveMailbox(): void
    {
        $this->requireCapability();
        $mailboxId = $this->postedId();
        check_admin_referer($this->nonceAction('save', $mailboxId), 'mailbox_nonce');
        $current = $mailboxId > 0 ? $this->mailboxes->findMailboxById($mailboxId) : null;

        if ($mailboxId > 0 && $current === null) {
            wp_die(esc_html__('The mailbox could not be found.', 'adct-parish-intake'), '', [
                'response' => 404,
            ]);
        }

        $password = $this->postText('password');

        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            wp_die(esc_html__('The mailbox password contains an unsupported control character.', 'adct-parish-intake'), '', [
                'response' => 400,
            ]);
        }

        try {
            $settings = $this->validator->validate([
                'label' => sanitize_text_field($this->postText('label')),
                'host' => sanitize_text_field($this->postText('host')),
                'port' => $this->postText('port'),
                'encryption' => sanitize_key($this->postText('encryption')),
                'username' => sanitize_text_field($this->postText('username')),
                'inbox_folder' => sanitize_text_field($this->postText('inbox_folder')),
                'processed_folder' => sanitize_text_field($this->postText('processed_folder')),
                'max_message_size_mb' => $this->postText('max_message_size_mb'),
                'active' => isset($_POST['active']) ? '1' : '0',
            ], $current?->id ?? 0, $current?->sourceId ?? 0);
            $source = $this->saveSourceForMailbox($settings, $current);
            $settings = $settings->withIdentity($current?->id ?? 0, $source->id);

            // Withdrawn before the new host is saved, so a failure cannot leave them pointing at it.
            if ($current !== null && $current->accountFingerprint() !== $settings->accountFingerprint()) {
                $this->forgetAccountSecrets($current->secretScope());
            }

            $saved = $this->mailboxes->saveMailbox($settings, self::utcTimestamp($this->clock));
            $this->saveConstantApprovals($saved, $current);
            $this->savePassword($saved, $current, $password, isset($_POST['remove_password']));
        } catch (DomainException | InvalidArgumentException $failure) {
            wp_die(esc_html($failure->getMessage()), esc_html__('Mailbox update failed', 'adct-parish-intake'), [
                'response' => 400,
            ]);
        }

        $this->redirect(['saved' => 1, 'mailbox_id' => $saved->id]);
    }

    public function handleTestConnection(): void
    {
        $this->handleConnectionAction(false);
    }

    public function handleCreateProcessedFolder(): void
    {
        $this->handleConnectionAction(true);
    }

    private function handleConnectionAction(bool $createProcessedFolder): void
    {
        $this->requireCapability();
        $mailboxId = $this->postedId();
        $operation = $createProcessedFolder ? 'create_processed_folder' : 'test';
        check_admin_referer($this->nonceAction($operation, $mailboxId), 'mailbox_nonce');
        $settings = $this->mailboxes->findMailboxById($mailboxId);

        if ($settings === null) {
            wp_die(esc_html__('The mailbox could not be found.', 'adct-parish-intake'), '', [
                'response' => 404,
            ]);
        }

        $password = $this->secrets->resolveMailboxPassword($settings->secretScope(), $settings->accountFingerprint());
        $result = $createProcessedFolder
            ? $this->connectionTest->createProcessedFolder($settings, $password)
            : $this->connectionTest->test($settings, $password);

        $this->redirect([
            'test_result' => $result->status->value,
            'mailbox_id' => $settings->id,
            'waiting_count' => $result->waitingCount,
        ]);
    }

    private function renderMailboxRow(MailboxSettings $settings): void
    {
        $source = $this->sources->findSource($settings->sourceId);
        $skippedMessages = $this->inboundMessages->findRecentSkippedMessagesBySourceId($settings->sourceId, 3);
        $skippedAttachments = $this->inboundMessages->findRecentSkippedAttachmentsBySourceId(
            $settings->sourceId,
            5
        );
        $screeningMessages = $this->inboundMessages->findRecentScreeningMessagesBySourceId(
            $settings->sourceId,
            5
        );
        ?>
        <tr>
            <td>
                <strong><?php echo esc_html($settings->label); ?></strong>
                <br /><code><?php echo esc_html($settings->username); ?></code>
            </td>
            <td>
                <code><?php echo esc_html($settings->host); ?>:<?php echo esc_html((string) $settings->port); ?></code>
                <br /><?php echo esc_html($this->encryptionLabel($settings->encryption)); ?>
                <br />TLS certificate verification on
            </td>
            <td>
                Inbox: <code><?php echo esc_html($settings->inboxFolder); ?></code>
                <br />Processed: <code><?php echo esc_html($settings->processedFolder); ?></code>
                <br />Maximum message size: <?php echo esc_html((string) intdiv($settings->maxMessageSizeBytes, 1024 * 1024)); ?> MB
            </td>
            <td>
                <strong>Mailbox setting:</strong> <?php echo $settings->active ? 'Active' : 'Inactive'; ?>
                <?php if ($source !== null) : ?>
                    <dl class="mailbox-health">
                        <dt>Source status</dt>
                        <dd><?php echo esc_html(ucfirst($source->status)); ?></dd>
                        <dt>Last checked</dt>
                        <dd><?php echo esc_html($source->lastCheckedAt === null ? 'Not yet' : $source->lastCheckedAt . ' UTC'); ?></dd>
                        <dt>Last success</dt>
                        <dd><?php echo esc_html($source->lastSuccessAt === null ? 'Not yet' : $source->lastSuccessAt . ' UTC'); ?></dd>
                        <dt>Consecutive failures</dt>
                        <dd><?php echo esc_html((string) $source->consecutiveFailures); ?></dd>
                        <dt>Last error</dt>
                        <dd><?php echo esc_html($source->lastError ?? '—'); ?></dd>
                    </dl>
                <?php else : ?>
                    <p class="description">The linked email source could not be found.</p>
                <?php endif; ?>
                <?php if ($skippedMessages !== []) : ?>
                    <div class="notice notice-warning inline">
                        <p><strong>Skipped messages (too large or unreadable)</strong></p>
                        <ul>
                            <?php foreach ($skippedMessages as $message) : ?>
                                <li>
                                    <?php echo esc_html((string) ($message['received_at'] ?? '')); ?>:
                                    <?php echo esc_html((string) ($message['error'] ?? 'Message exceeded the configured size limit.')); ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <?php if ($skippedAttachments !== []) : ?>
                    <div class="notice notice-warning inline">
                        <p><strong>Skipped attachments</strong></p>
                        <ul>
                            <?php foreach ($skippedAttachments as $attachment) : ?>
                                <li>
                                    <?php echo esc_html((string) ($attachment['filename'] ?? 'Attachment')); ?>
                                    (<?php echo esc_html((string) ($attachment['mime_type'] ?? 'unknown type')); ?>,
                                    <?php echo esc_html(number_format_i18n((int) ($attachment['size_bytes'] ?? 0))); ?> bytes):
                                    <?php echo esc_html($this->attachmentSkipReason((string) ($attachment['status'] ?? ''))); ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <?php $this->renderRecentScreeningMessages($screeningMessages); ?>
            </td>
            <td>
                <a class="button button-secondary" href="<?php echo esc_url($this->pageUrl([
                    'action' => 'edit',
                    'id' => $settings->id,
                ])); ?>">Edit</a>
                <?php $this->renderTestForm($settings); ?>
                <?php $this->renderConnectionResult($settings); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * @param list<array{
     *     received_at: string,
     *     auth_results: string|null,
     *     is_auto_reply: int|string,
     *     confirmation_status: string|null,
     *     confirmation_reason: string|null
     * }> $messages
     */
    private function renderRecentScreeningMessages(array $messages): void
    {
        if ($messages === []) {
            return;
        }
        ?>
        <div class="notice notice-info inline">
            <p><strong>Recent message screening and confirmation</strong></p>
            <ul>
                <?php foreach ($messages as $message) : ?>
                    <?php $authentication = $this->authenticationSummary($message['auth_results'] ?? null); ?>
                    <li>
                        <?php echo esc_html((string) ($message['received_at'] ?? '')); ?> UTC:
                        <?php if ((int) ($message['is_auto_reply'] ?? 0) === 1) : ?>
                            <strong>No confirmation: automated or list mail detected.</strong>
                        <?php endif; ?>
                        <?php $confirmation = $this->confirmationSummary($message); ?>
                        <?php if ($confirmation !== null) : ?>
                            <strong>Confirmation: <?php echo esc_html($confirmation); ?>.</strong>
                        <?php endif; ?>
                        <?php echo esc_html($authentication['summary']); ?>
                        <?php if ($authentication['reported_dmarc_failure']) : ?>
                            <strong>Review flag: reported DMARC fail; do not apply a verified contact's change instantly.</strong>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /**
     * @param array{confirmation_status: string|null, confirmation_reason: string|null} $message
     */
    private function confirmationSummary(array $message): ?string
    {
        $status = $message['confirmation_status'] ?? null;

        if (! is_string($status) || $status === '') {
            return null;
        }

        $statusLabel = match ($status) {
            'queued' => 'queued for delivery',
            'sent' => 'accepted by the mail transport',
            'suppressed' => 'suppressed',
            'failed' => 'delivery failed',
            default => 'status unavailable',
        };
        $reason = $message['confirmation_reason'] ?? null;
        $reasonLabel = match ($reason) {
            'blocked_sender' => 'sender is blocked',
            'automated_or_list' => 'automated or list mail',
            'no_safe_recipient' => 'no safe confirmation address',
            'no_candidates' => 'no draft event candidates',
            'test_mode' => 'blocked by the test-mode allow-list',
            'delivery_failed' => 'outbound queue reached terminal failure',
            'queue_conflict' => 'confirmation queue conflict needs review',
            'raw_message_unavailable' => 'stored message headers are unavailable',
            null => null,
            default => 'reason unavailable',
        };

        return $reasonLabel === null
            ? $statusLabel
            : $statusLabel . ': ' . $reasonLabel;
    }

    /**
     * @return array{summary: string, reported_dmarc_failure: bool}
     */
    private function authenticationSummary(mixed $json): array
    {
        if (! is_string($json) || trim($json) === '') {
            return [
                'summary' => 'No SPF/DKIM/DMARC verdicts recorded.',
                'reported_dmarc_failure' => false,
            ];
        }

        try {
            $results = AuthenticationResults::fromJson($json);
        } catch (InvalidArgumentException | JsonException) {
            return [
                'summary' => 'Authentication summary unavailable: stored results are invalid.',
                'reported_dmarc_failure' => false,
            ];
        }

        $summaries = [];

        foreach (AuthenticationResult::METHODS as $method) {
            $verdicts = array_map(
                static fn (AuthenticationResult $result): string => strtoupper($result->result)
                    . ($result->trusted ? ' (trusted gateway claim)' : ' (unverified claim)'),
                $results->checksFor($method)
            );
            $summaries[] = strtoupper($method) . ': '
                . ($verdicts === [] ? 'not reported' : implode(', ', $verdicts));
        }

        return [
            'summary' => implode('; ', $summaries),
            'reported_dmarc_failure' => $results->hasReportedDmarcFailure(),
        ];
    }

    private function renderTestForm(MailboxSettings $settings): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="adct_pi_test_mailbox" />
            <input type="hidden" name="mailbox_id" value="<?php echo esc_attr((string) $settings->id); ?>" />
            <?php wp_nonce_field($this->nonceAction('test', $settings->id), 'mailbox_nonce'); ?>
            <button type="submit" class="button button-secondary">Test connection</button>
        </form>
        <?php
    }

    private function renderConnectionResult(MailboxSettings $settings): void
    {
        if (absint($this->getText('mailbox_id')) !== $settings->id) {
            return;
        }

        $status = MailboxConnectionTestStatus::tryFrom(sanitize_key($this->getText('test_result')));

        if ($status === null) {
            return;
        }

        $result = new MailboxConnectionTestResult(
            $status,
            absint($this->getText('waiting_count')),
            $settings->processedFolder
        );
        $noticeClass = $result->isSuccessful()
            ? 'notice-success'
            : ($result->needsProcessedFolder() ? 'notice-warning' : 'notice-error');
        ?>
        <div class="notice <?php echo esc_attr($noticeClass); ?> inline">
            <p><?php echo esc_html($result->message()); ?></p>
        </div>
        <?php if ($result->needsProcessedFolder()) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="adct_pi_create_mailbox_processed_folder" />
                <input type="hidden" name="mailbox_id" value="<?php echo esc_attr((string) $settings->id); ?>" />
                <?php wp_nonce_field(
                    $this->nonceAction('create_processed_folder', $settings->id),
                    'mailbox_nonce'
                ); ?>
                <button type="submit" class="button button-secondary">Create processed folder</button>
            </form>
        <?php endif; ?>
        <?php
    }

    private function renderForm(?MailboxSettings $settings): void
    {
        $mailboxId = $settings?->id ?? 0;
        $prefix = 'mailbox-' . ($mailboxId > 0 ? (string) $mailboxId : 'new');
        $encryption = $settings?->encryption ?? MailboxEncryption::SSL;
        $scope = $settings?->secretScope();
        $constantName = $scope === null
            ? null
            : $this->secrets->mailboxConstantName($scope, $settings->accountFingerprint());
        $mailboxConstantName = $scope === null
            ? null
            : Secrets::constantName(Secrets::IMAP_PASSWORD, $scope);
        $hasStoredPassword = $scope !== null
            && $this->secrets->hasStoredOption(Secrets::IMAP_PASSWORD, $scope);
        $storedPasswordUsable = $scope !== null
            && $this->secrets->hasStoredMailboxPassword($scope, $settings->accountFingerprint());
        $ownConstantWaiting = $scope !== null
            && $constantName === null
            && $this->secrets->isConstantConfigured(Secrets::IMAP_PASSWORD, $scope);
        $sharedDefined = $this->secrets->isSharedMailboxPasswordDefined();
        $sharedApproved = $scope !== null
            && $this->secrets->isSharedMailboxPasswordApproved($scope, $settings->accountFingerprint());
        $canApproveShared = current_user_can('manage_options');
        ?>
        <div class="wrap">
            <h1><?php echo $settings === null ? 'Add mailbox' : 'Edit mailbox'; ?></h1>
            <p><a href="<?php echo esc_url($this->pageUrl()); ?>">&larr; Back to mailboxes</a></p>
            <p>Connection settings are stored in the plugin database. Passwords are stored separately in a non-autoloaded WordPress option when no password constant is configured; they are not encrypted by this plugin.</p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="adct_pi_save_mailbox" />
                <input type="hidden" name="mailbox_id" value="<?php echo esc_attr((string) $mailboxId); ?>" />
                <?php wp_nonce_field($this->nonceAction('save', $mailboxId), 'mailbox_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-label">Label</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-label" class="regular-text" name="label" type="text" maxlength="191" required value="<?php echo esc_attr($settings?->label ?? ''); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-host">IMAP host</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-host" class="regular-text" name="host" type="text" maxlength="253" required value="<?php echo esc_attr($settings?->host ?? ''); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-port">Port</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-port" name="port" type="number" min="1" max="65535" step="1" required value="<?php echo esc_attr((string) ($settings?->port ?? MailboxSettings::DEFAULT_PORT)); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-encryption">Encryption</label></th>
                        <td>
                            <select id="<?php echo esc_attr($prefix); ?>-encryption" name="encryption" required>
                                <?php foreach ([MailboxEncryption::SSL, MailboxEncryption::STARTTLS] as $value) : ?>
                                    <option value="<?php echo esc_attr($value->value); ?>" <?php selected($encryption->value, $value->value); ?>>
                                        <?php echo esc_html($this->encryptionLabel($value)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-username">Username / email address</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-username" class="regular-text" name="username" type="email" maxlength="191" required value="<?php echo esc_attr($settings?->username ?? ''); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-password">Password</label></th>
                        <td>
                            <?php if ($constantName !== null) : ?>
                                <p><strong>Set in wp-config.php.</strong> This mailbox uses <code><?php echo esc_html($constantName); ?></code>; a database password is ignored.</p>
                                <?php if ($hasStoredPassword) : ?>
                                    <label><input type="checkbox" name="remove_password" value="1" /> Remove saved password</label>
                                <?php endif; ?>
                            <?php else : ?>
                                <?php if ($ownConstantWaiting) : ?>
                                    <p class="description"><code><?php echo esc_html((string) $mailboxConstantName); ?></code> is set in wp-config.php but is not used until an administrator saves this mailbox, which approves it for this host and username.</p>
                                <?php elseif ($mailboxConstantName !== null) : ?>
                                    <p class="description">To use wp-config.php for this mailbox, define <code><?php echo esc_html($mailboxConstantName); ?></code>.</p>
                                <?php else : ?>
                                    <p class="description">After saving this mailbox, its form will show the per-mailbox password constant name.</p>
                                <?php endif; ?>
                                <input id="<?php echo esc_attr($prefix); ?>-password" class="regular-text" name="password" type="password" autocomplete="new-password" />
                                <?php if ($storedPasswordUsable) : ?>
                                    <p class="description">A password is saved. Leave blank to keep it.</p>
                                    <label><input type="checkbox" name="remove_password" value="1" /> Remove saved password</label>
                                <?php elseif ($hasStoredPassword) : ?>
                                    <p class="description">The saved password was not entered for this host and username and is not used. Enter it again.</p>
                                    <label><input type="checkbox" name="remove_password" value="1" /> Remove saved password</label>
                                <?php else : ?>
                                    <p class="description">Enter a password, or save the mailbox and configure its password constant before testing.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($sharedDefined && $canApproveShared) : ?>
                                <label><input type="checkbox" name="approve_shared_password" value="1" <?php checked($sharedApproved); ?> /> Use the shared <code><?php echo esc_html(Secrets::constantName(Secrets::IMAP_PASSWORD)); ?></code> password for this host and username</label>
                                <p class="description">Approval is tied to the host and username: changing either withdraws it.</p>
                            <?php elseif ($sharedDefined && ! $sharedApproved) : ?>
                                <p class="description">The shared <code><?php echo esc_html(Secrets::constantName(Secrets::IMAP_PASSWORD)); ?></code> password is only used after an administrator approves this host and username.</p>
                            <?php endif; ?>
                            <p class="description">Changing the host or username removes the saved password and withdraws any wp-config.php approval; enter the password again.</p>
                            <p class="description">Database passwords are not encrypted by this plugin. Prefer a wp-config.php constant where practical.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-inbox">Inbox folder</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-inbox" class="regular-text" name="inbox_folder" type="text" maxlength="191" required value="<?php echo esc_attr($settings?->inboxFolder ?? 'INBOX'); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-processed">Processed folder</label></th>
                        <td><input id="<?php echo esc_attr($prefix); ?>-processed" class="regular-text" name="processed_folder" type="text" maxlength="191" required value="<?php echo esc_attr($settings?->processedFolder ?? 'Processed'); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($prefix); ?>-max-size">Maximum message size (MB)</label></th>
                        <td>
                            <input id="<?php echo esc_attr($prefix); ?>-max-size" name="max_message_size_mb" type="number" min="1" max="<?php echo esc_attr((string) MailboxSettingsValidator::MAX_MESSAGE_SIZE_MB); ?>" step="1" required value="<?php echo esc_attr((string) intdiv($settings?->maxMessageSizeBytes ?? MailboxSettings::DEFAULT_MAX_MESSAGE_SIZE_BYTES, 1024 * 1024)); ?>" />
                            <p class="description">Choose between 1 and 30 MB. Messages above this limit are rejected before their body is downloaded.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Mailbox status</th>
                        <td>
                            <label for="<?php echo esc_attr($prefix); ?>-active">
                                <input id="<?php echo esc_attr($prefix); ?>-active" name="active" type="checkbox" value="1" <?php checked($settings?->active ?? true); ?> />
                                Active
                            </label>
                        </td>
                    </tr>
                </table>
                <?php submit_button($settings === null ? 'Add mailbox' : 'Save mailbox', 'primary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    private function saveSourceForMailbox(
        MailboxSettings $settings,
        ?MailboxSettings $current
    ): Source {
        $identifier = SourceType::normalizeIdentifier(SourceType::EMAIL, $settings->username);
        $source = $current === null
            ? $this->sources->findGlobalEmailSource($identifier)
            : $this->sources->findSource($current->sourceId);

        if ($current !== null && $source === null) {
            throw new DomainException('The mailbox email source could not be found.');
        }

        if ($source !== null && ($source->parishId !== null || $source->type !== SourceType::EMAIL)) {
            throw new DomainException('A mailbox must use an archdiocese-wide email source.');
        }

        if ($current !== null && $source !== null) {
            $matchingSource = $this->sources->findGlobalEmailSource($identifier);

            if ($matchingSource !== null && $matchingSource->id !== $source->id) {
                throw new DomainException('An archdiocese-wide source already uses this email address.');
            }
        }

        if (
            $current === null
            && $source !== null
            && $this->mailboxes->findMailboxBySourceId($source->id) !== null
        ) {
            throw new DomainException('This email source is already linked to a mailbox.');
        }

        return $this->sourceRegistry->save(new Source(
            $source?->id ?? 0,
            null,
            SourceType::EMAIL,
            $identifier,
            SourceRole::OFFICIAL,
            $source?->status ?? SourceStatus::ACTIVE,
            $source?->pollIntervalMinutes,
            $source?->lastCheckedAt,
            $source?->lastSuccessAt,
            $source?->lastItemAt,
            $source?->consecutiveFailures ?? 0,
            $source?->lastError
        ));
    }

    /** Removes every password and approval tied to the mailbox's previous host and username. */
    private function forgetAccountSecrets(string $scope): void
    {
        if (! $this->secrets->revokeSharedMailboxPassword($scope) || ! $this->secrets->revokeMailboxConstant($scope)) {
            throw new RuntimeException('The wp-config.php password approval could not be removed.');
        }

        $this->deleteSavedPassword($scope);
    }

    /**
     * Only an administrator may allow a wp-config.php constant, and only for the saved host and username.
     * The mailbox's own constant is approved by an administrator's save; the shared one needs its box ticked.
     * A non-administrator's save leaves approvals alone; a changed host or username no longer matches them.
     */
    private function saveConstantApprovals(MailboxSettings $settings, ?MailboxSettings $current): void
    {
        $scope = $settings->secretScope();
        $accountChanged = $current !== null && $current->accountFingerprint() !== $settings->accountFingerprint();

        if (
            current_user_can('manage_options')
            && $this->secrets->isConstantConfigured(Secrets::IMAP_PASSWORD, $scope)
            && ! $this->secrets->approveMailboxConstant($scope, $settings->accountFingerprint())
        ) {
            throw new RuntimeException('The mailbox password constant approval could not be saved.');
        }

        if (current_user_can('manage_options') && isset($_POST['approve_shared_password'])) {
            if (! $this->secrets->approveSharedMailboxPassword($scope, $settings->accountFingerprint())) {
                throw new RuntimeException('The shared mailbox password approval could not be saved.');
            }

            return;
        }

        if (
            (current_user_can('manage_options') || $accountChanged)
            && ! $this->secrets->revokeSharedMailboxPassword($scope)
        ) {
            throw new RuntimeException('The shared mailbox password approval could not be removed.');
        }
    }

    private function savePassword(
        MailboxSettings $settings,
        ?MailboxSettings $current,
        string $password,
        bool $removePassword
    ): void {
        $scope = $settings->secretScope();
        // A password must never follow a mailbox to another server or account.
        $accountChanged = $current !== null && $current->accountFingerprint() !== $settings->accountFingerprint();

        if (
            $this->secrets->mailboxConstantName($scope, $settings->accountFingerprint()) !== null
            || $removePassword
            || ($accountChanged && trim($password) === '')
        ) {
            $this->deleteSavedPassword($scope);

            return;
        }

        if (trim($password) === '') {
            return;
        }

        if (! $this->secrets->storeMailboxPassword($scope, $settings->accountFingerprint(), $password)) {
            throw new RuntimeException('The mailbox password could not be saved.');
        }
    }

    private function deleteSavedPassword(string $scope): void
    {
        if (! $this->secrets->forgetMailboxPassword($scope)) {
            throw new RuntimeException('The saved mailbox password could not be removed.');
        }
    }

    private function postedId(): int
    {
        $value = trim($this->postText('mailbox_id'));

        if (preg_match('/\A\d+\z/D', $value) !== 1) {
            wp_die(esc_html__('The mailbox selection is invalid.', 'adct-parish-intake'), '', [
                'response' => 400,
            ]);
        }

        return (int) $value;
    }

    private function nonceAction(string $operation, int $mailboxId): string
    {
        return 'adct_pi_mailbox_' . $operation . '_' . $mailboxId;
    }

    private function encryptionLabel(MailboxEncryption $encryption): string
    {
        return match ($encryption) {
            MailboxEncryption::SSL => 'SSL/TLS',
            MailboxEncryption::STARTTLS => 'STARTTLS',
            MailboxEncryption::NONE => 'Unencrypted',
        };
    }

    private function attachmentSkipReason(string $status): string
    {
        return match ($status) {
            AttachmentStoragePolicy::STATUS_SKIPPED_SIZE => 'exceeds the 15 MiB attachment limit',
            AttachmentStoragePolicy::STATUS_SKIPPED_TYPE => 'unsupported MIME type',
            AttachmentStoragePolicy::STATUS_SKIPPED_SIGNATURE => 'content does not match the declared MIME type',
            default => 'attachment was not stored',
        };
    }
}
