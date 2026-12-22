<?php

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Parsing\Ai\AiTimeBudget;
use ADCT\ParishIntake\Core\Parsing\Ai\NullAiProvider;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\Pipeline;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Parsing\SectionSkipper;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Ports\AiProviderInterface;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\SettingsAuditRecorder;
use ADCT\ParishIntake\Infra\Http\CallGate;
use ADCT\ParishIntake\Infra\Http\HttpClient;
use ADCT\ParishIntake\Infra\Settings\Secrets;
use ADCT\ParishIntake\Intake\Ai\OpenAiCompatibleProvider;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\Ocr\OcrSettings;
use ADCT\ParishIntake\Intake\Ocr\OcrSpaceProvider;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderSettings;
use ADCT\ParishIntake\Confirm\ConfirmationFollowUpSettings;
use ADCT\ParishIntake\Directory\ParishReminderSettings;
use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\Review\Attachments\OcrControl;
use ADCT\ParishIntake\Review\Attachments\PreviewableImage;
use ADCT\ParishIntake\Infra\Database\Schema;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The Parish Intake top-level menu, its Settings screen and the Manual parser screen.
 *
 * Settings saves are validated as a whole before anything is written, and every save writes at most one audit row.
 */
final class ParserPage
{
    private const SETTINGS_CAPABILITY = Capabilities::MANAGE_SETTINGS;
    private const REVIEW_CAPABILITY = Capabilities::REVIEW;
    private const REPORTS_CAPABILITY = Capabilities::VIEW_REPORTS;
    /** The API key is sent to the base URL, so only an administrator may point it somewhere new. */
    private const BASE_URL_CAPABILITY = 'manage_options';
    private const SECTION_KEYWORDS_OPTION = 'adct_parish_intake_section_keywords';
    private const BASE_URL_OPTION = 'adct_parish_intake_ai_base_url';
    private const MENU_SLUG = 'toplevel_page_adct-parish-intake';
    /** Bump whenever assets/ocr.js or assets/ocr.css changes, so browsers do not keep a cached copy. */
    private const ASSET_VERSION = '1.0.0';
    private const AI_PROVIDERS = [
        'none' => 'None',
        'openrouter' => 'OpenRouter',
        'groq' => 'Groq',
        'ollama' => 'Local Ollama',
        'custom' => 'Other OpenAI-compatible endpoint',
    ];
    /** @var array<string, array{0: string, 1: float}> Form field => [option, default]. */
    private const CONFIDENCE_SETTINGS = [
        'confidence_threshold' => ['adct_parish_intake_confidence_threshold', ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD],
        'field_confidence_threshold' => ['adct_parish_intake_field_confidence_threshold', ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD],
    ];

    private bool $settingsSaveSucceeded = false;
    private ?string $settingsSaveError = null;
    private ?OcrControl $ocrControl = null;
    private bool $ocrAssetsEnqueued = false;

    public function __construct(
        private Schema $schema,
        private PipelineFactory $pipelineFactory,
        private StaticReportGenerator $reportGenerator,
        private HttpClient $httpClient,
        private CallGate $aiGate,
        private Secrets $secrets,
        private ?AttachmentRepository $attachments = null,
        private ?AttachmentImageEndpoint $imageEndpoint = null,
        private string $pluginFile = '',
        private ?AuditLogRepository $audit = null,
        private ActorResolver $actorResolver = new ActorResolver(),
        private ?AiTimeBudget $aiTimeBudget = null
    ) {
    }

    /**
     * Loads the OCR module on the Manual parser screen, and only when it has a control to bind to (ADR 0018).
     * `admin_enqueue_scripts` runs on every admin page, so the screen is checked before the poster query runs.
     */
    public function enqueueOcrAssets(?string $hookSuffix = null): void
    {
        if ($this->ocrAssetsEnqueued || $hookSuffix !== self::MENU_SLUG || $this->recentImages() === []) {
            return;
        }

        $this->ocrAssetsEnqueued = true;
        $this->ocr()->enqueue(self::ASSET_VERSION);
    }

    public function createConfiguredPipeline(bool $allowAi = false): Pipeline
    {
        $settings = $this->settings();

        return $this->pipelineFactory->create([
            'ai_enabled' => $allowAi && $settings['ai_enabled'],
            'ai_threshold' => $settings['ai_threshold'],
            'ai_provider' => $allowAi ? $this->buildAiProvider() : new NullAiProvider(),
            // One budget per request, shared by every pipeline (message) in the run.
            'ai_time_budget' => $this->aiTimeBudget ??= new AiTimeBudget(),
            'section_keywords' => $settings['section_keywords'],
            'confidence_threshold' => $settings['confidence_threshold'],
            'field_confidence_threshold' => $settings['field_confidence_threshold'],
        ]);
    }

    public function registerMenu(): void
    {
        add_menu_page('Parish Intake', 'Parish Intake', self::REVIEW_CAPABILITY, 'adct-parish-intake', [$this, 'renderManualParserPage'], 'dashicons-email-alt2', 58);
        add_submenu_page('adct-parish-intake', 'Parish Intake Settings', 'Settings', self::SETTINGS_CAPABILITY, 'adct-parish-intake-settings', [$this, 'renderSettingsPage']);
        add_submenu_page('adct-parish-intake', 'Parish Intake Manual Parser', 'Manual parser', self::REVIEW_CAPABILITY, 'adct-parish-intake-manual-parser', [$this, 'renderManualParserPage']);
    }

    public function maybeHandleSettings(): void
    {
        if (! is_admin() || ! current_user_can(self::SETTINGS_CAPABILITY)
            || ! isset($_POST['adct_parish_intake_settings_nonce'], $_POST['adct_parish_intake_save_settings'])) {
            return;
        }

        check_admin_referer('adct_parish_intake_save_settings', 'adct_parish_intake_settings_nonce');
        $recorder = new SettingsAuditRecorder([
            Secrets::optionName(Secrets::AI_API_KEY),
            Secrets::optionName(Secrets::IMAP_PASSWORD),
            Secrets::optionName(Secrets::OCR_API_KEY),
        ]);

        if (isset($_POST['reset_section_keywords'])) {
            $this->save($recorder, self::SECTION_KEYWORDS_OPTION, SectionSkipper::defaultKeywordLists());
            $this->recordSettingsAudit($recorder);

            return;
        }

        $this->settingsSaveError = $this->saveSettings($recorder);
        $this->settingsSaveSucceeded = $this->settingsSaveError === null;

        if ($this->settingsSaveSucceeded) {
            $this->recordSettingsAudit($recorder);
        }
    }

    /** Validates the whole form first, so a refused save writes nothing; returns the refusal, or null once saved. */
    private function saveSettings(SettingsAuditRecorder $recorder): ?string
    {
        $flag = static fn (string $field): string => isset($_POST[$field]) ? '1' : '0';
        $text = static fn (string $field, string $default): string => sanitize_text_field(wp_unslash($_POST[$field] ?? $default));
        $retention = RetentionSettings::fromValues(
            $flag('retention_raw_enabled'),
            wp_unslash($_POST['retention_raw_days'] ?? null),
            $flag('retention_processed_enabled'),
            wp_unslash($_POST['retention_processed_days'] ?? null),
            $flag('retention_action_tokens_enabled'),
            $flag('retention_audit_enabled')
        );
        // OCR is validated on its own, so an unusable cap is not blamed on the retention settings.
        $ocr = OcrSettings::fromValues($flag('ocr_enabled'), wp_unslash($_POST['ocr_daily_call_limit'] ?? ''));

        if (($error = $retention->configurationError() ?? $ocr->configurationError()) !== null) {
            return $error;
        }
        // ADR 0029: an unusable reminder or expiry period stops the save rather than being guessed at.
        try {
            $followUps = ConfirmationFollowUpSettings::fromValues(
                wp_unslash($_POST['confirmation_reminder_days'] ?? self::followUps()->reminderDays),
                wp_unslash($_POST['confirmation_expiry_days'] ?? self::followUps()->expiryDays)
            );
            // ADR 0030: the same for the parish reminder periods.
            $parishReminders = ParishReminderSettings::fromValues(
                isset($_POST['parish_reminders_enabled']),
                wp_unslash($_POST['parish_default_cadence_days'] ?? self::parishReminders()->defaultCadenceDays),
                wp_unslash($_POST['parish_reminder_gap_days'] ?? self::parishReminders()->minimumGapDays)
            );
        } catch (InvalidArgumentException $invalid) {
            return $invalid->getMessage() . ' Nothing was saved.';
        }

        // A key is only read where it would be stored; a mangled one stops the save like any invalid field.
        try {
            $apiKey = $this->postedSecret('openrouter_api_key', 'remove_openrouter_api_key', Secrets::AI_API_KEY);
            $ocrKey = $this->postedSecret('ocr_api_key', 'remove_ocr_api_key', Secrets::OCR_API_KEY);
        } catch (InvalidArgumentException) {
            return 'An API key contains a control character such as a tab or line break. Nothing was saved; paste the key again.';
        }

        $baseUrl = esc_url_raw(wp_unslash($_POST['ai_base_url'] ?? OpenAiCompatibleProvider::DEFAULT_URL));
        $storedBaseUrl = (string) get_option(self::BASE_URL_OPTION, OpenAiCompatibleProvider::DEFAULT_URL);
        $isAdministrator = current_user_can(self::BASE_URL_CAPABILITY);
        // Both sides are normalised alike, so a readonly field posted back unchanged never counts as a change.
        $unchanged = array_map(static fn (string $url): string => esc_url_raw(trim($url)), [$storedBaseUrl, $this->configuredBaseUrl()]);

        if (! $isAdministrator && ! in_array($baseUrl, $unchanged, true)) {
            return 'Only an administrator can change the AI API base URL, because the API key is sent to it. Nothing was saved.';
        }

        $this->save($recorder, 'adct_parish_intake_ai_enabled', $flag('ai_enabled'));
        $this->save($recorder, 'adct_parish_intake_ai_provider', $text('ai_provider', 'none'));
        $this->save($recorder, 'adct_parish_intake_openrouter_model', $text('openrouter_model', OpenAiCompatibleProvider::FREE_MODEL));
        if ($isAdministrator) {
            $this->save($recorder, self::BASE_URL_OPTION, $baseUrl);
        }
        $this->saveSecret($recorder, Secrets::AI_API_KEY, 'remove_openrouter_api_key', $apiKey);
        $this->saveSecret($recorder, Secrets::OCR_API_KEY, 'remove_ocr_api_key', $ocrKey);
        $this->save($recorder, OcrSettings::ENABLED_OPTION, $ocr->isEnabled() ? '1' : '0');
        $this->save($recorder, OcrSettings::DAILY_CALL_LIMIT_OPTION, (string) $ocr->dailyCallLimit());
        $this->save($recorder, 'adct_parish_intake_ai_threshold', (string) max(0, min(1, (float) wp_unslash($_POST['ai_threshold'] ?? '0.55'))));

        // An absent checkbox is "off", so the switch is always written; an unusable period keeps the stored one.
        update_option(ApprovalReminderSettings::ENABLED_OPTION, $flag('approval_reminders_enabled'));
        $reminderDays = self::days(wp_unslash($_POST['approval_reminders_days'] ?? null), ApprovalReminderSettings::MAX_DAYS);

        if ($reminderDays !== null) {
            update_option(ApprovalReminderSettings::DAYS_OPTION, (string) $reminderDays);
        }

        if (isset($_POST['confirmation_reminder_days']) || isset($_POST['confirmation_expiry_days'])) {
            $this->save($recorder, ConfirmationFollowUpSettings::REMINDER_DAYS_OPTION, (string) $followUps->reminderDays);
            $this->save($recorder, ConfirmationFollowUpSettings::EXPIRY_DAYS_OPTION, (string) $followUps->expiryDays);
        }

        if (isset($_POST['parish_default_cadence_days'])) {
            $this->save($recorder, ParishReminderSettings::ENABLED_OPTION, $parishReminders->enabled ? '1' : '0');
            $this->save($recorder, ParishReminderSettings::CADENCE_OPTION, (string) $parishReminders->defaultCadenceDays);
            $this->save($recorder, ParishReminderSettings::GAP_OPTION, (string) $parishReminders->minimumGapDays);
        }

        foreach (self::CONFIDENCE_SETTINGS as $field => [$option]) {
            $submitted = wp_unslash($_POST[$field] ?? null);

            // A missing or non-numeric field keeps the stored value: 0 or 1 would publish or queue everything.
            if (is_scalar($submitted) && is_numeric($submitted)) {
                $this->save($recorder, $option, (string) max(0.0, min(1.0, (float) $submitted)));
            }
        }

        $submittedKeywords = wp_unslash($_POST['section_keywords'] ?? []);
        $keywordLists = [];

        foreach (array_keys(SectionSkipper::CATEGORIES) as $category) {
            $value = is_array($submittedKeywords) ? ($submittedKeywords[$category] ?? null) : null;

            if (is_string($value)) {
                $keywordLists[$category] = array_map('sanitize_text_field', preg_split('/\R/u', $value) ?: []);
            }
        }

        $this->save($recorder, self::SECTION_KEYWORDS_OPTION, SectionSkipper::sanitizeKeywordLists($keywordLists));

        foreach ([
            RetentionSettings::RAW_ENABLED_OPTION => $retention->rawCleanupEnabled() ? '1' : '0',
            RetentionSettings::RAW_DAYS_OPTION => (string) $retention->rawRetentionDays(),
            RetentionSettings::PROCESSED_ENABLED_OPTION => $retention->processedCleanupEnabled() ? '1' : '0',
            RetentionSettings::PROCESSED_DAYS_OPTION => (string) $retention->processedRetentionDays(),
            RetentionSettings::ACTION_TOKENS_ENABLED_OPTION => $retention->actionTokenCleanupEnabled() ? '1' : '0',
            RetentionSettings::AUDIT_ENABLED_OPTION => $retention->auditCleanupEnabled() ? '1' : '0',
        ] as $option => $value) {
            $this->save($recorder, $option, $value);
        }

        return null;
    }

    /** Records and writes one option together, so a setting cannot be written without being audited. */
    private function save(SettingsAuditRecorder $recorder, string $option, mixed $value): void
    {
        $recorder->record($option, get_option($option), $value);
        update_option($option, $value);
    }

    /** The recorder knows the option is a secret: it records "set" or "removed", never the key. */
    private function saveSecret(SettingsAuditRecorder $recorder, string $secretId, string $removeField, string $value): void
    {
        $option = Secrets::optionName($secretId);

        if (isset($_POST[$removeField])) {
            $recorder->recordRemoval($option, get_option($option));
            delete_option($option);
        } elseif ($value !== '') {
            $recorder->record($option, get_option($option), $value);
            $this->secrets->store($secretId, null, $value);
        }
    }

    /**
     * The posted key to store, or '' when none would be stored (remove ticked, constant defined, blank).
     *
     * @throws InvalidArgumentException when a key that would be stored contains a control character.
     */
    private function postedSecret(string $field, string $removeField, string $secretId): string
    {
        $value = $_POST[$field] ?? null;

        if (! is_string($value) || isset($_POST[$removeField]) || $this->secrets->isConstantConfigured($secretId)) {
            return '';
        }

        return Secrets::clean(wp_unslash($value));
    }

    /** No row when nothing changed: a log full of "nothing changed" rows buries the ones that matter. */
    private function recordSettingsAudit(SettingsAuditRecorder $recorder): void
    {
        if ($this->audit === null || ! $recorder->hasChanges()) {
            return;
        }

        try {
            $this->audit->write($this->actorResolver->actor(), AuditAction::SETTINGS_UPDATED, AuditSubjectType::SETTINGS, 0, $recorder->toDetails());
        } catch (RuntimeException $failure) {
            error_log('[ADCT Parish Intake] The settings audit row could not be written (' . $failure->getMessage() . ').');
        }
    }

    public function renderSettingsPage(): void
    {
        if (! current_user_can(self::SETTINGS_CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'adct-parish-intake'));
        }

        $settings = $this->settings();
        $retention = RetentionSettings::current();
        $unreadablePosters = $this->unreadablePosters();
        $notFree = ! str_ends_with($settings['openrouter_model'], ':free');
        ?>
        <div class="wrap">
            <h1>Parish Intake Settings</h1>
            <p>Use this screen to configure the parser. Manual test parsing is available under <strong>Parish Intake → Manual parser</strong>.</p>
            <?php if ($this->settingsSaveError !== null) : ?>
                <div class="notice notice-error"><p><?php echo esc_html($this->settingsSaveError); ?></p></div>
            <?php elseif ($this->settingsSaveSucceeded) : ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
            <?php endif; ?>

            <h2>AI fallback</h2>
            <p>The parser runs locally first. AI is only used by the background inbox processing job when you enable it and a message scores below the confidence threshold. Manual parser requests never call AI.</p>
            <?php if ($settings['ai_enabled'] && $notFree) : ?>
                <div class="notice notice-warning"><p><strong>AI cost warning:</strong> This model is not marked <code>:free</code>. It may incur charges; other providers and even free-tier endpoints may have quotas or fees. Check your provider's pricing before processing mail.</p></div>
            <?php endif; ?>
            <?php if ($retention->configurationError() !== null) : ?>
                <div class="notice notice-error"><p><strong>Retention cleanup is not configured safely.</strong> <?php echo esc_html($retention->configurationError()); ?></p></div>
            <?php elseif ($retention->hasAnyCleanupEnabled()) : ?>
                <div class="notice notice-warning"><p><strong>Retention cleanup is on.</strong> Raw files, attachments, expired tokens and old audit rows will be removed automatically if you enable their separate switches. Deletions are permanent.</p></div>
            <?php endif; ?>
            <form method="post">
                <?php wp_nonce_field('adct_parish_intake_save_settings', 'adct_parish_intake_settings_nonce'); ?>
                <input type="hidden" name="adct_parish_intake_save_settings" value="1" />
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Enable AI fallback</th><td>
                        <label><input type="checkbox" name="ai_enabled" value="1" <?php checked($settings['ai_enabled']); ?> /> Use AI only when the rule-based parser is not confident enough.</label>
                        <p class="description">Leave this off if you want all parsing to stay fully deterministic and offline-first.</p>
                    </td></tr>
                    <tr><th scope="row">Provider</th><td>
                        <select name="ai_provider">
                            <?php foreach (self::AI_PROVIDERS as $value => $label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['ai_provider'], $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">Choose which AI provider to call when fallback is enabled.</p>
                    </td></tr>
                    <tr><th scope="row">Model</th><td>
                        <input class="regular-text" type="text" name="openrouter_model" value="<?php echo esc_attr($settings['openrouter_model']); ?>" />
                        <p class="description">Default OpenRouter model: <code><?php echo esc_html(OpenAiCompatibleProvider::FREE_MODEL); ?></code>. Free models have rate limits and availability may change. Choose a model your provider supports.</p>
                        <?php if ($notFree) : ?><p class="description"><strong>Not marked free: this model may incur charges.</strong> Check the provider's pricing.</p><?php endif; ?>
                    </td></tr>
                    <tr><th scope="row">API base URL</th><td>
                        <input class="regular-text" type="url" name="ai_base_url" value="<?php echo esc_attr($settings['ai_base_url']); ?>"<?php echo current_user_can(self::BASE_URL_CAPABILITY) ? '' : ' readonly'; ?> />
                        <p class="description">Include <code>/v1</code> where required; the plugin appends <code>/chat/completions</code>. HTTPS required except loopback local Ollama. No external URLs from email are fetched. Only an administrator can change it, because the API key is sent to it.</p>
                    </td></tr>
                    <tr><th scope="row">Provider API key</th><td>
                        <?php $this->renderKeyField('openrouter_api_key', 'remove_openrouter_api_key', $settings['openrouter_api_key_is_constant'], $settings['openrouter_api_key_is_saved'], '<p class="description">Set in wp-config.php</p>', 'Paste a valid API key only when you need to add or replace it.'); ?>
                    </td></tr>
                    <tr><th scope="row">AI threshold</th><td>
                        <input type="number" step="0.05" min="0" max="1" name="ai_threshold" value="<?php echo esc_attr((string) $settings['ai_threshold']); ?>" />
                        <p class="description">Messages scoring below this confidence value will be sent to the AI fallback when enabled.</p>
                    </td></tr>
                </table>
                <h2>Confidence and review</h2>
                <p>Each extracted field is scored on the evidence behind it, and the event score is derived from those field scores. A field the parser had to invent scores zero and lowers the event score, so guessing cannot make a notice look reliable.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Review threshold</th><td>
                        <input type="number" step="0.05" min="0" max="1" name="confidence_threshold" value="<?php echo esc_attr((string) $settings['confidence_threshold']); ?>" />
                        <p class="description">Events scoring below this value go to a human for approval instead of being published. Lower it to review more, raise it to review less.</p>
                    </td></tr>
                    <tr><th scope="row">Field confidence threshold</th><td>
                        <input type="number" step="0.05" min="0" max="1" name="field_confidence_threshold" value="<?php echo esc_attr((string) $settings['field_confidence_threshold']); ?>" />
                        <p class="description">A field scoring below this value is marked as needing attention on the confirmation email and the review screen. The event title and date are always treated this way.</p>
                    </td></tr>
                </table>
                <h2>Retention and cleanup</h2>
                <p>Retention cleanup is off by default. Enable only what you need and set clear retention periods first, because the plugin deletes data permanently once it is eligible. Raw-data pruning removes stored `.eml` files and related attachment files after the retention period; Processed-folder pruning removes only messages with exact plugin move receipts and matching mailbox identity and UIDVALIDITY. Existing or untracked mailbox messages are never pruned. Expired action tokens are removed after 30 days past expiry and audit log rows older than 24 months are pruned only when their separate switches are enabled.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Raw message retention</th><td>
                        <label><input type="checkbox" name="retention_raw_enabled" value="1" <?php checked($settings['retention_raw_enabled']); ?> /> Delete stored `.eml` files and attachments after the retention period</label>
                        <p class="description">Keep the message row and metadata, but remove the raw mail and attachment files after the selected number of days. Leave this off if you still need raw mail for review or reprocessing.</p>
                        <label for="adct-pi-retention-raw-days">Delete after</label>
                        <input id="adct-pi-retention-raw-days" type="number" min="1" step="1" name="retention_raw_days" value="<?php echo esc_attr((string) $settings['retention_raw_days']); ?>" />
                        <span class="description">days</span>
                    </td></tr>
                    <tr><th scope="row">Processed folder pruning</th><td>
                        <label><input type="checkbox" name="retention_processed_enabled" value="1" <?php checked($settings['retention_processed_enabled']); ?> /> Delete eligible plugin-moved messages from the Processed folder</label>
                        <p class="description">Only messages moved by this plugin with an exact server-provided UID mapping are eligible, and only while the mailbox identity and folder UIDVALIDITY still match. Existing or untracked messages are never deleted. Safe deletion also requires UIDPLUS; without it, cleanup fails closed and leaves messages in place.</p>
                        <label for="adct-pi-retention-processed-days">Prune after</label>
                        <input id="adct-pi-retention-processed-days" type="number" min="1" step="1" name="retention_processed_days" value="<?php echo esc_attr((string) $settings['retention_processed_days']); ?>" />
                        <span class="description">days</span>
                    </td></tr>
                    <tr><th scope="row">Action token cleanup</th><td>
                        <label><input type="checkbox" name="retention_action_tokens_enabled" value="1" <?php checked($settings['retention_action_tokens_enabled']); ?> /> Delete expired confirmation, login and approval tokens after 30 days</label>
                        <p class="description">This removes only tokens whose own expiry date has already passed.</p>
                    </td></tr>
                    <tr><th scope="row">Audit log cleanup</th><td>
                        <label><input type="checkbox" name="retention_audit_enabled" value="1" <?php checked($settings['retention_audit_enabled']); ?> /> Delete audit log rows older than 24 months</label>
                        <p class="description">Keep this off if you need a longer review or compliance trail.</p>
                    </td></tr>
                </table>
                <h2>Poster image OCR</h2>
                <p>Some parishes send a poster as a photograph or a scan with no text anyone can copy out. Leave this off and those posters are simply listed as unread, exactly as they are today. Turn it on and the plugin sends the picture to <?php echo esc_html(OcrSpaceProvider::PROVIDER_NAME); ?>, a third party, and reads the text back.</p>
                <p class="description"><strong>What leaves this site if you turn this on:</strong> the image attachment itself and nothing else. The sender's address, the parish name, the message body, the subject and any other attachment are never sent with it. The image goes to <?php echo esc_html(OcrSpaceProvider::DEFAULT_ENDPOINT); ?> over HTTPS, and the OCR.space account that owns the key is the only party that can see it. The free tier keeps the text of what it reads, so do not enable this for posters carrying anything sensitive.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Read poster images automatically</th><td>
                        <label><input type="checkbox" name="ocr_enabled" value="1" <?php checked($settings['ocr_enabled']); ?> /> Send unreadable poster images to <?php echo esc_html(OcrSpaceProvider::PROVIDER_NAME); ?> to be read</label>
                        <p class="description">Off by default. Switching it on is the whole opt-in: until this box is ticked, no image is read, copied or sent.</p>
                    </td></tr>
                    <tr><th scope="row">OCR.space API key</th><td>
                        <?php $this->renderKeyField('ocr_api_key', 'remove_ocr_api_key', $settings['ocr_api_key_is_constant'], $settings['ocr_api_key_is_saved'], '<p><strong>Configured in <code>wp-config.php</code>.</strong> The plugin reads the constant and ignores the stored value.</p>', 'Paste a valid ' . OcrSpaceProvider::PROVIDER_NAME . ' key only when you need to add or replace it. A saved key is never shown again.'); ?>
                    </td></tr>
                    <tr><th scope="row">Daily reading limit</th><td>
                        <label for="adct-pi-ocr-daily-limit">Read at most</label>
                        <input id="adct-pi-ocr-daily-limit" type="number" min="<?php echo esc_attr((string) OcrSettings::MIN_DAILY_CALL_LIMIT); ?>" max="<?php echo esc_attr((string) OcrSettings::MAX_DAILY_CALL_LIMIT); ?>" step="1" name="ocr_daily_call_limit" value="<?php echo esc_attr((string) $settings['ocr_daily_call_limit']); ?>" />
                        <span class="description">posters a day</span>
                        <p class="description">Defaults to <?php echo esc_html((string) OcrSettings::DEFAULT_DAILY_CALL_LIMIT); ?>. Past the limit, posters are left unread rather than queued, so a busy Monday cannot spend the account's allowance.</p>
                    </td></tr>
                    <tr><th scope="row">Posters that still need reading</th><td>
                        <?php if ($unreadablePosters === []) : ?>
                            <p>Nothing is waiting. Every poster received so far has been read.</p>
                        <?php else : ?>
                            <ul>
                                <?php foreach ($unreadablePosters as $poster) : ?>
                                    <li><?php echo esc_html((string) $poster['filename']); ?> &mdash; <?php echo esc_html($this->posterStatusLabel((string) $poster['status'])); ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="description">A poster stays here until something reads it, so nothing is lost when reading is switched off.</p>
                        <?php endif; ?>
                    </td></tr>
                </table>
                <h2>Approval reminders</h2>
                <p>When an event sits in an approval queue with no decision, the daily monitoring job can email the approvers once, to say it is still waiting. Each event gets at most one reminder per approver. Approvers can also switch their own reminders off on their WordPress profile.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Send approval reminders</th><td>
                        <label><input type="checkbox" name="approval_reminders_enabled" value="1" <?php checked($settings['approval_reminders_enabled']); ?> /> Email approvers when an event has been waiting for a decision</label>
                    </td></tr>
                    <tr><th scope="row">Reminder period</th><td>
                        <label for="adct-pi-reminder-days">Remind after</label>
                        <input id="adct-pi-reminder-days" type="number" min="1" max="<?php echo esc_attr((string) ApprovalReminderSettings::MAX_DAYS); ?>" step="1" name="approval_reminders_days" value="<?php echo esc_attr((string) $settings['approval_reminders_days']); ?>" />
                        <span class="description">days waiting</span>
                        <p class="description">Defaults to <?php echo esc_html((string) ApprovalReminderSettings::DEFAULT_DAYS); ?> days. The check runs once a day, so a reminder goes out on the first run after the period elapses.</p>
                    </td></tr>
                </table>
                <h2>Unanswered confirmations</h2>
                <p>When a parish does not answer its confirmation email, it gets one reminder; later the events expire, their links stop working and they appear under Expired in the review queue. Both periods count from the latest preview, so a reply with changes restarts them. The check runs every hour.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="adct-pi-confirmation-reminder-days">Send one reminder after</label></th><td>
                        <input id="adct-pi-confirmation-reminder-days" type="number" min="1" max="<?php echo esc_attr((string) ConfirmationFollowUpSettings::MAX_REMINDER_DAYS); ?>" step="1" name="confirmation_reminder_days" value="<?php echo esc_attr((string) $settings['confirmation_reminder_days']); ?>" />
                        <span class="description">days (1 to <?php echo esc_html((string) ConfirmationFollowUpSettings::MAX_REMINDER_DAYS); ?>, default <?php echo esc_html((string) ConfirmationFollowUpSettings::DEFAULT_REMINDER_DAYS); ?>)</span>
                    </td></tr>
                    <tr><th scope="row"><label for="adct-pi-confirmation-expiry-days">Expire after</label></th><td>
                        <input id="adct-pi-confirmation-expiry-days" type="number" min="<?php echo esc_attr((string) ConfirmationFollowUpSettings::MIN_EXPIRY_DAYS); ?>" max="<?php echo esc_attr((string) ConfirmationFollowUpSettings::MAX_EXPIRY_DAYS); ?>" step="1" name="confirmation_expiry_days" value="<?php echo esc_attr((string) $settings['confirmation_expiry_days']); ?>" />
                        <span class="description">days (<?php echo esc_html(ConfirmationFollowUpSettings::MIN_EXPIRY_DAYS . ' to ' . ConfirmationFollowUpSettings::MAX_EXPIRY_DAYS); ?>, default <?php echo esc_html((string) ConfirmationFollowUpSettings::DEFAULT_EXPIRY_DAYS); ?>, later than the reminder and at most 14 days after it)</span>
                    </td></tr>
                </table>
                <h2>Parish reminders</h2>
                <p>Each parish is expected to send news every so often (its cadence, set on the parish screen). <strong>Parish Intake → Overdue parishes</strong> lists the parishes we have not heard from in time. With reminders on, the daily job emails the contacts of an overdue parish who have <em>Receives reminders</em> ticked, unless the parish's own reminder switch is off. A parish gets at most one reminder per cadence period, and never two closer together than the gap below.</p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Send parish reminders</th><td>
                        <label><input type="checkbox" name="parish_reminders_enabled" value="1" <?php checked($settings['parish_reminders']->enabled); ?> /> Email overdue parishes (off by default)</label>
                    </td></tr>
                    <tr><th scope="row"><label for="adct-pi-parish-cadence">Default cadence</label></th><td>
                        <input id="adct-pi-parish-cadence" type="number" min="1" max="<?php echo esc_attr((string) ParishReminderSettings::MAX_DAYS); ?>" step="1" name="parish_default_cadence_days" value="<?php echo esc_attr((string) $settings['parish_reminders']->defaultCadenceDays); ?>" />
                        <span class="description">days, for a parish with no cadence of its own (default <?php echo esc_html((string) ParishReminderSettings::DEFAULT_CADENCE_DAYS); ?>)</span>
                    </td></tr>
                    <tr><th scope="row"><label for="adct-pi-parish-gap">Minimum gap between reminders</label></th><td>
                        <input id="adct-pi-parish-gap" type="number" min="1" max="<?php echo esc_attr((string) ParishReminderSettings::MAX_DAYS); ?>" step="1" name="parish_reminder_gap_days" value="<?php echo esc_attr((string) $settings['parish_reminders']->minimumGapDays); ?>" />
                        <span class="description">days (default <?php echo esc_html((string) ParishReminderSettings::DEFAULT_MINIMUM_GAP_DAYS); ?>)</span>
                    </td></tr>
                </table>
                <h2>Skip non-event bulletin sections</h2>
                <p>These phrases help keep routine or sensitive bulletin sections out of event candidates and AI enrichment. Matching is case- and punctuation-insensitive; a skipped section continues until the next heading. Leave a category blank to use its built-in defaults.</p>
                <table class="form-table" role="presentation">
                    <?php foreach (SectionSkipper::CATEGORIES as $category => $label) : ?>
                        <tr><th scope="row"><?php echo esc_html($label); ?></th><td>
                            <textarea class="large-text code" rows="4" name="section_keywords[<?php echo esc_attr($category); ?>]"><?php echo esc_textarea(implode("\n", $settings['section_keywords'][$category])); ?></textarea>
                            <p class="description">Enter one heading or leading phrase per line.</p>
                        </td></tr>
                    <?php endforeach; ?>
                </table>
                <p>
                    <button class="button" type="submit" name="reset_section_keywords" value="1">Reset section keywords to defaults</button>
                    <span class="description">This changes only the section keyword lists.</span>
                </p>
                <?php submit_button('Save settings'); ?>
            </form>

            <h2>Email inbox processing</h2>
            <p>Configure mailbox connections under <strong>Parish Intake → Mailboxes</strong>. Stored messages appear in <strong>Parish Intake → Inbox</strong> with their processing status and any action needed.</p>
            <p class="description">Reprocessing uses the protected copy already stored by the plugin. It does not reconnect to the mailbox, change its checkpoint, or send confirmation email.</p>
        </div>
        <?php
    }

    /**
     * One API key field. A saved key is never echoed back: the field is always empty and only says whether one is
     * saved, with a control to remove it so removal never needs a database edit.
     */
    private function renderKeyField(string $field, string $removeField, bool $isConstant, bool $isSaved, string $constantNote, string $prompt): void
    {
        $remove = '<label><input type="checkbox" name="' . esc_attr($removeField) . '" value="1" /> Remove saved key</label>';

        if ($isConstant) {
            echo $constantNote . ($isSaved ? '<p class="description">A database key is also saved.</p>' . $remove : ''); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.

            return;
        }

        echo '<input class="regular-text" type="password" name="' . esc_attr($field) . '" value="" autocomplete="new-password" />';
        echo $isSaved // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
            ? '<p class="description">A key is saved. Leave blank to keep it.</p>' . $remove
            : '<p class="description">' . esc_html($prompt) . '</p>';
    }

    public function renderManualParserPage(): void
    {
        if (! current_user_can(self::REVIEW_CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'adct-parish-intake'));
        }

        $outcome = null;
        $report = null;
        $canViewReports = current_user_can(self::REPORTS_CAPABILITY);

        if (isset($_POST['adct_parish_intake_generate_report'])) {
            if (! $canViewReports) {
                wp_die(esc_html__('You do not have permission to generate reports.', 'adct-parish-intake'), '', ['response' => 403]);
            }

            check_admin_referer('adct_parish_intake_generate_report', 'adct_parish_intake_report_nonce');
            $report = $this->reportGenerator->generate();
        } elseif (isset($_POST['adct_parish_intake_parse_nonce'], $_POST['adct_parish_intake_parse'])) {
            check_admin_referer('adct_parish_intake_parse', 'adct_parish_intake_parse_nonce');
            $text = static fn (string $field, string $default = ''): string => sanitize_text_field(wp_unslash($_POST[$field] ?? $default));
            $message = new Message(
                $text('source_type', 'email'),
                $text('source_identifier', 'manual-admin'),
                sanitize_email(wp_unslash($_POST['sender_email'] ?? '')),
                $text('sender_name'),
                $text('subject'),
                sanitize_textarea_field(wp_unslash($_POST['body'] ?? ''))
            );
            $outcome = $this->createConfiguredPipeline()->parseAll($message);
            $this->schema->insertMessageResult($message, $outcome->getPrimaryResult());
            $report = $canViewReports ? $this->reportGenerator->generate() : null;
        }

        $recent = $this->schema->fetchRecent();
        $unreadablePdfs = $this->unreadablePdfs();
        $posterImages = $this->recentImages();
        $fields = [
            ['Source type', 'text', 'regular-text', 'source_type', 'email', 'The channel this message came from, for example <code>email</code>, <code>webform</code>, or <code>manual-test</code>.'],
            ['Message identifier', 'text', 'regular-text', 'source_identifier', 'manual-admin', 'A reference that helps you trace the original item later, for example an inbox UID, message ID, or a label like <code>manual-admin</code>.'],
            ['Sender email', 'email', 'regular-text', 'sender_email', '', 'A verified address linked to one parish fills that parish and its default venue; other senders are matched from message text.'],
            ['Sender name', 'text', 'regular-text', 'sender_name', '', ''],
            ['Subject', 'text', 'large-text', 'subject', '', ''],
        ];
        ?>
        <div class="wrap">
            <h1>Parish Intake Manual Parser</h1>
            <p>Use this screen to test the parser with a pasted message and store the result. Every detected candidate is shown; the legacy prototype table stores the first candidate, or the notice result when none is detected. Configuration lives under <strong>Parish Intake → Settings</strong>.</p>

            <h2>Parse a message</h2>
            <form method="post">
                <?php wp_nonce_field('adct_parish_intake_parse', 'adct_parish_intake_parse_nonce'); ?>
                <input type="hidden" name="adct_parish_intake_parse" value="1" />
                <table class="form-table" role="presentation">
                    <?php foreach ($fields as [$label, $type, $class, $name, $value, $help]) : ?>
                        <tr><th scope="row"><?php echo esc_html($label); ?></th><td>
                            <input type="<?php echo esc_attr($type); ?>" class="<?php echo esc_attr($class); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>" />
                            <?php if ($help !== '') : ?><p class="description"><?php echo $help; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></p><?php endif; ?>
                        </td></tr>
                    <?php endforeach; ?>
                    <tr><th scope="row">Body</th><td><textarea class="large-text code" rows="12" name="body"></textarea></td></tr>
                </table>
                <?php submit_button('Parse and save'); ?>
            </form>

            <?php if ($canViewReports) : ?>
                <form method="post">
                    <?php wp_nonce_field('adct_parish_intake_generate_report', 'adct_parish_intake_report_nonce'); ?>
                    <button class="button" type="submit" name="adct_parish_intake_generate_report" value="1">Generate static report only</button>
                </form>
            <?php endif; ?>

            <?php if ($outcome) : ?>
                <h2>Latest parse outcome</h2>
                <?php if (preg_grep('/^possible_missed_event_after_skipped_section: /', $outcome->getNotes()) !== []) : ?>
                    <div class="notice notice-warning"><p><?php echo esc_html__('A skipped private section may contain an event after a blank line. Review the original message manually; the skipped text was not parsed or sent to AI.', 'adct-parish-intake'); ?></p></div>
                <?php endif; ?>
                <pre><?php echo esc_html(wp_json_encode($outcome->toArray(), JSON_PRETTY_PRINT)); ?></pre>
            <?php endif; ?>

            <?php if ($report && ! empty($report['url'])) : ?>
                <p><strong>Static snapshot:</strong> <a href="<?php echo esc_url($report['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($report['url']); ?></a></p>
            <?php endif; ?>

            <?php if ($unreadablePdfs !== []) : ?>
                <div class="notice notice-warning">
                    <p><strong><?php echo esc_html__('PDF posters that could not be read', 'adct-parish-intake'); ?></strong></p>
                    <p><?php echo esc_html__('These PDFs arrived as attachments but produced no text, so any event in them must be entered by hand. The email around them was still processed.', 'adct-parish-intake'); ?></p>
                    <ul>
                        <?php foreach ($unreadablePdfs as $pdf) : ?>
                            <li>
                                <code><?php echo esc_html((string) ($pdf['filename'] ?? '')); ?></code> &mdash; <?php echo esc_html($this->pdfStatusLabel((string) ($pdf['status'] ?? ''))); ?>
                                <?php if ((string) ($pdf['updated_at'] ?? '') !== '') : ?><br /><small><?php echo esc_html((string) $pdf['updated_at']); ?> UTC</small><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($posterImages !== []) : ?>
                <h2>Recent poster images</h2>
                <p><?php echo esc_html__('These images arrived as attachments and were not read by the parser, so any event in them must be entered by hand. You can read the text off a poster here in your own browser: nothing is uploaded, and nothing is saved.', 'adct-parish-intake'); ?></p>
                <div class="adct-ocr-list">
                    <?php foreach ($posterImages as $image) : ?>
                        <div class="adct-ocr-list__item">
                            <code><?php echo esc_html($image->filename); ?></code>
                            <?php echo $this->ocr()->render($this->imageEndpoint->imageUrl($image->attachmentId), 'adct-ocr-result-' . $image->attachmentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- OcrControl escapes every part. ?>
                            <label class="adct-ocr-list__label">
                                <?php echo esc_html__('Text you read from this poster', 'adct-parish-intake'); ?>
                                <textarea id="adct-ocr-result-<?php echo esc_attr((string) $image->attachmentId); ?>" rows="4" class="large-text"></textarea>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <h2>Recent stored parses</h2>
            <table class="widefat striped">
                <thead><tr><th>ID</th><th>Created</th><th>Sender</th><th>Classification</th><th>Title</th><th>Confidence</th><th>AI</th></tr></thead>
                <tbody>
                <?php if ($recent === []) : ?>
                    <tr><td colspan="7">No stored parses yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($recent as $row) : ?>
                    <tr>
                        <?php foreach (['id', 'created_at', 'sender_email', 'classification', 'title', 'extraction_confidence'] as $column) : ?>
                            <td><?php echo esc_html((string) $row[$column]); ?></td>
                        <?php endforeach; ?>
                        <td><?php echo ! empty($row['ai_used']) ? 'yes' : 'no'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function buildAiProvider(): AiProviderInterface
    {
        $provider = get_option('adct_parish_intake_ai_provider', 'none');

        if (get_option('adct_parish_intake_ai_enabled', '0') !== '1' || ! in_array($provider, ['openrouter', 'groq', 'ollama', 'custom'], true)) {
            return new NullAiProvider();
        }

        return new OpenAiCompatibleProvider(
            $this->configuredBaseUrl(),
            $this->configuredModel(),
            $this->secrets->resolve(Secrets::AI_API_KEY),
            $provider,
            $this->httpClient,
            $this->aiGate
        );
    }

    /** The on-demand OCR control, built once per request from the plugin's own asset URLs (ADR 0018). */
    private function ocr(): OcrControl
    {
        return $this->ocrControl ??= new OcrControl(
            plugins_url('assets/ocr.js', $this->pluginFile),
            plugins_url('assets/ocr.css', $this->pluginFile),
            plugins_url('assets/ocr-settings.js', $this->pluginFile)
        );
    }

    /**
     * The posters an operator can still read in their browser. Only rows that pass `PreviewableImage` get a control,
     * so an image that is not browser-readable or is missing from disk falls back to manual entry.
     *
     * @return list<PreviewableImage>
     */
    private function recentImages(): array
    {
        if ($this->imageEndpoint === null || ! current_user_can(self::REVIEW_CAPABILITY)) {
            return [];
        }

        $rows = $this->attachmentWarnings('findRecentImages', 'recent image attachments');

        return array_values(array_filter(array_map(PreviewableImage::fromRow(...), $rows)));
    }

    /** @return list<array{filename: string, status: string, updated_at: string}> */
    private function unreadablePdfs(): array
    {
        return $this->attachmentWarnings('findRecentUnreadablePdfs', 'unreadable PDF attachment warnings');
    }

    /**
     * Posters still waiting to be read, newest first. This screen is how an operator notices a backlog.
     *
     * @return list<array{filename: string, status: string, updated_at: string}>
     */
    private function unreadablePosters(): array
    {
        return $this->attachmentWarnings('findRecentUnreadableImages', 'unreadable poster attachment warnings');
    }

    /** A repository failure must not take the screen down with it, so it is logged by class only and renders nothing. */
    private function attachmentWarnings(string $method, string $what): array
    {
        if ($this->attachments === null) {
            return [];
        }

        try {
            return $this->attachments->{$method}(5);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Could not load ' . $what . ' (' . get_class($failure) . ').');

            return [];
        }
    }

    private function pdfStatusLabel(string $status): string
    {
        return match ($status) {
            PdfExtractionResult::STATUS_NO_TEXT_LAYER => 'No text layer (likely a scan)',
            PdfExtractionResult::STATUS_SKIPPED_SIZE => 'Too large to read',
            PdfExtractionResult::STATUS_SKIPPED_PAGE_LIMIT => 'Too many pages',
            PdfExtractionResult::STATUS_SKIPPED_TIMEOUT => 'Took too long to read',
            PdfExtractionResult::STATUS_FAILED => 'Could not be opened',
            default => 'Not read',
        };
    }

    /** Why one poster was not read, in the operator's words. */
    private function posterStatusLabel(string $status): string
    {
        return match ($status) {
            OcrExtractionResult::STATUS_NO_TEXT => 'No text could be read from it',
            OcrExtractionResult::STATUS_SKIPPED_SIZE => 'Too large to read automatically',
            OcrExtractionResult::STATUS_SKIPPED_TYPE => 'Not a format that can be read',
            OcrExtractionResult::STATUS_SKIPPED_TIMEOUT => 'Took too long to read',
            OcrExtractionResult::STATUS_SKIPPED_RATE_LIMIT => "Today's read limit was reached",
            OcrExtractionResult::STATUS_NOT_CONFIGURED => 'Poster OCR was not configured when it arrived',
            OcrExtractionResult::STATUS_FAILED => 'Could not be read automatically',
            default => 'Not read',
        };
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $flag = static fn (string $option, string $default = '0'): bool => get_option($option, $default) === '1';
        $keywords = get_option(self::SECTION_KEYWORDS_OPTION, []);
        $ocr = OcrSettings::current();
        $confidence = [];

        foreach (self::CONFIDENCE_SETTINGS as $field => [$option, $default]) {
            $value = get_option($option, (string) $default);
            $confidence[$field] = is_numeric($value) && (float) $value >= 0.0 && (float) $value <= 1.0 ? (float) $value : $default;
        }

        return $confidence + [
            'ai_enabled' => $flag('adct_parish_intake_ai_enabled'),
            'ai_provider' => (string) get_option('adct_parish_intake_ai_provider', 'none'),
            'openrouter_model' => $this->configuredModel(),
            'ai_base_url' => $this->configuredBaseUrl(),
            'openrouter_api_key_is_constant' => $this->secrets->isConstantConfigured(Secrets::AI_API_KEY),
            'openrouter_api_key_is_saved' => $this->secrets->hasStoredOption(Secrets::AI_API_KEY),
            'ai_threshold' => (float) get_option('adct_parish_intake_ai_threshold', '0.55'),
            'retention_raw_enabled' => $flag(RetentionSettings::RAW_ENABLED_OPTION),
            'retention_raw_days' => self::days(get_option(RetentionSettings::RAW_DAYS_OPTION), PHP_INT_MAX) ?? RetentionSettings::DEFAULT_RAW_DAYS,
            'retention_processed_enabled' => $flag(RetentionSettings::PROCESSED_ENABLED_OPTION),
            'retention_processed_days' => self::days(get_option(RetentionSettings::PROCESSED_DAYS_OPTION), PHP_INT_MAX) ?? RetentionSettings::DEFAULT_PROCESSED_DAYS,
            'retention_action_tokens_enabled' => $flag(RetentionSettings::ACTION_TOKENS_ENABLED_OPTION),
            'retention_audit_enabled' => $flag(RetentionSettings::AUDIT_ENABLED_OPTION),
            'ocr_enabled' => $ocr->isEnabled(),
            'ocr_daily_call_limit' => $ocr->dailyCallLimit(),
            'ocr_api_key_is_constant' => $this->secrets->isConstantConfigured(Secrets::OCR_API_KEY),
            'ocr_api_key_is_saved' => $this->secrets->hasStoredOption(Secrets::OCR_API_KEY),
            'approval_reminders_enabled' => $flag(ApprovalReminderSettings::ENABLED_OPTION, '1'),
            // A bad stored period renders the default rather than an empty field.
            'approval_reminders_days' => self::days(get_option(ApprovalReminderSettings::DAYS_OPTION), ApprovalReminderSettings::MAX_DAYS) ?? ApprovalReminderSettings::DEFAULT_DAYS,
            'confirmation_reminder_days' => self::followUps()->reminderDays,
            'confirmation_expiry_days' => self::followUps()->expiryDays,
            'parish_reminders' => self::parishReminders(),
            'section_keywords' => is_array($keywords) ? SectionSkipper::sanitizeKeywordLists($keywords) : SectionSkipper::defaultKeywordLists(),
        ];
    }

    /** The stored reminder and expiry periods, or the defaults when they are unusable. */
    private static function followUps(): ConfirmationFollowUpSettings
    {
        try {
            return ConfirmationFollowUpSettings::fromValues(
                get_option(ConfirmationFollowUpSettings::REMINDER_DAYS_OPTION, ConfirmationFollowUpSettings::DEFAULT_REMINDER_DAYS),
                get_option(ConfirmationFollowUpSettings::EXPIRY_DAYS_OPTION, ConfirmationFollowUpSettings::DEFAULT_EXPIRY_DAYS)
            );
        } catch (InvalidArgumentException) {
            return new ConfirmationFollowUpSettings();
        }
    }

    /** The stored parish reminder settings (ADR 0030), with the defaults for unusable periods. */
    private static function parishReminders(): ParishReminderSettings
    {
        $enabled = get_option(ParishReminderSettings::ENABLED_OPTION, '0') === '1';
        try {
            return ParishReminderSettings::fromValues(
                $enabled,
                get_option(ParishReminderSettings::CADENCE_OPTION, ParishReminderSettings::DEFAULT_CADENCE_DAYS),
                get_option(ParishReminderSettings::GAP_OPTION, ParishReminderSettings::DEFAULT_MINIMUM_GAP_DAYS)
            );
        } catch (InvalidArgumentException) {
            return new ParishReminderSettings($enabled);
        }
    }

    /** A whole number of days from 1 to $max, or null when the value is unusable. */
    private static function days(mixed $value, int $max): ?int
    {
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        return is_int($days) ? $days : null;
    }

    private function configuredModel(): string
    {
        $value = defined('ADCT_PI_AI_MODEL') ? constant('ADCT_PI_AI_MODEL') : get_option('adct_parish_intake_openrouter_model', OpenAiCompatibleProvider::FREE_MODEL);

        return $value === 'openrouter/auto' ? OpenAiCompatibleProvider::FREE_MODEL : trim((string) $value);
    }

    private function configuredBaseUrl(): string
    {
        return trim((string) (defined('ADCT_PI_AI_BASE_URL') ? constant('ADCT_PI_AI_BASE_URL') : get_option(self::BASE_URL_OPTION, OpenAiCompatibleProvider::DEFAULT_URL)));
    }
}
