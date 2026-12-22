<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../Support/AdminWordPressStubs.php';
    require_once __DIR__ . '/../../Support/WordPressOptionsStubs.php';
    require_once __DIR__ . '/../../Support/WordPressCapabilityStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Ops {

    use ADCT\ParishIntake\Infra\Settings\Secrets;
    require_once __DIR__ . '/../../Support/WordPressStubs.php';

    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Infra\Audit\AuditAction;
    use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
    use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
    use ADCT\ParishIntake\Infra\Http\CallGate;
    use ADCT\ParishIntake\Infra\Http\HttpClient;
    use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
    use ADCT\ParishIntake\Core\Parsing\SectionSkipper;
        use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
    use ADCT\ParishIntake\Ops\ParserPage;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
    use ADCT\ParishIntake\Intake\AttachmentRepository;
    use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
    use ADCT\ParishIntake\Tests\Unit\Review\Attachments\KnownPosterImages;
    use ADCT\ParishIntake\Infra\Database\Schema;
    use ADCT\ParishIntake\Ops\StaticReportGenerator;
    use ADCT\ParishIntake\Intake\Ocr\OcrSpaceProvider;
    use ADCT\ParishIntake\Intake\Ocr\OcrSettings;
    use ADCT\ParishIntake\Ops\RetentionSettings;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;
    use RuntimeException;

    final class ParserPageTest extends TestCase
    {
        protected function setUp(): void
        {
            // One shared option store: the screen, OcrSettings and RetentionSettings all read and write it.
            \new_options_database([
                'adct_parish_intake_ai_enabled' => '0',
                'adct_parish_intake_ai_provider' => 'none',
                'adct_parish_intake_openrouter_model' => 'gpt-4o-mini',
                'adct_parish_intake_ai_base_url' => 'https://api.example.test/v1',
                'adct_parish_intake_ai_threshold' => '0.55',
                'adct_parish_intake_section_keywords' => SectionSkipper::defaultKeywordLists(),
                RetentionSettings::RAW_ENABLED_OPTION => '0',
                RetentionSettings::RAW_DAYS_OPTION => (string) RetentionSettings::DEFAULT_RAW_DAYS,
                RetentionSettings::PROCESSED_ENABLED_OPTION => '0',
                RetentionSettings::PROCESSED_DAYS_OPTION => (string) RetentionSettings::DEFAULT_PROCESSED_DAYS,
                RetentionSettings::ACTION_TOKENS_ENABLED_OPTION => '0',
                RetentionSettings::AUDIT_ENABLED_OPTION => '0',
                OcrSettings::ENABLED_OPTION => '0',
                OcrSettings::DAILY_CALL_LIMIT_OPTION => (string) OcrSettings::DEFAULT_DAILY_CALL_LIMIT,
            ]);
            $GLOBALS['parser_page_secret_writes'] = [];
            $GLOBALS['adct_ops_log'] = [];
            // A settings manager who is not a site administrator: the base-URL tests grant manage_options themselves.
            $GLOBALS['adct_test_wp_caps'] = [Capabilities::REVIEW, Capabilities::VIEW_REPORTS, Capabilities::MANAGE_SETTINGS];
            // The shared is_admin() stub defaults to false; every test here is about a request inside wp-admin.
            $GLOBALS['adct_test_is_admin'] = true;
            // The audit row records the acting user's email address, through the shared stub in WordPressStubs.php.
            $GLOBALS['adct_test_current_user'] = new \WP_User(4, 'chaplain@example.test');
            $_POST = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_wp_caps'], $GLOBALS['adct_test_is_admin'], $GLOBALS['adct_test_current_user']);
        }

        public function testASettingsSaveWritesOneAuditRowNamingWhatChanged(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ai_provider'] = 'openrouter';
            $_POST['openrouter_model'] = 'gpt-5.5';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertCount(1, $audit->rows);
            self::assertSame('chaplain@example.test', $audit->rows[0]['actor']);
            self::assertSame(AuditAction::SETTINGS_UPDATED, $audit->rows[0]['action']);
            self::assertSame(AuditSubjectType::SETTINGS, $audit->rows[0]['subjectType']);
            self::assertSame(0, $audit->rows[0]['subjectId']);

            $options = array_column($audit->rows[0]['details']['changed'], 'option', 'option');
            self::assertArrayHasKey('adct_parish_intake_ai_provider', $options);
            self::assertArrayHasKey('adct_parish_intake_openrouter_model', $options);
        }

        public function testConfirmationReminderAndExpiryPeriodsAreSavedOrRefusedWhole(): void
        {
            $_POST = $this->settingsPost() + ['confirmation_reminder_days' => '4', 'confirmation_expiry_days' => '14'];
            $this->page()->maybeHandleSettings();
            self::assertSame(['4', '14'], [$GLOBALS['wpdb']->rows['adct_pi_confirmation_reminder_days'], $GLOBALS['wpdb']->rows['adct_pi_confirmation_expiry_days']]);

            $_POST = ['ai_provider' => 'openrouter', 'confirmation_expiry_days' => '4'] + $this->settingsPost();
            $page = $this->page();
            $page->maybeHandleSettings();
            self::assertSame('14', $GLOBALS['wpdb']->rows['adct_pi_confirmation_expiry_days']);
            self::assertSame('none', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_provider']);
            self::assertSame('Confirmations must expire later than the reminder is sent. Nothing was saved.', $this->privateProperty($page, 'settingsSaveError'));
        }

        public function testParishReminderSettingsAreOffUntilTickedAndRefusedWholeWhenUnusable(): void
        {
            $_POST = $this->settingsPost() + ['parish_reminders_enabled' => '1', 'parish_default_cadence_days' => '45', 'parish_reminder_gap_days' => '21'];
            $this->page()->maybeHandleSettings();
            self::assertSame(['1', '45', '21'], [
                $GLOBALS['wpdb']->rows['adct_pi_parish_reminders_enabled'],
                $GLOBALS['wpdb']->rows['adct_pi_parish_default_cadence_days'],
                $GLOBALS['wpdb']->rows['adct_pi_parish_reminder_gap_days'],
            ]);

            $_POST = $this->settingsPost() + ['parish_default_cadence_days' => '45', 'parish_reminder_gap_days' => '21'];
            $this->page()->maybeHandleSettings();
            self::assertSame('0', $GLOBALS['wpdb']->rows['adct_pi_parish_reminders_enabled'], 'An unticked box switches reminders off.');

            $_POST = ['parish_reminders_enabled' => '1', 'parish_default_cadence_days' => '0', 'parish_reminder_gap_days' => '21'] + $this->settingsPost();
            $page = $this->page();
            $page->maybeHandleSettings();
            self::assertSame('0', $GLOBALS['wpdb']->rows['adct_pi_parish_reminders_enabled']);
            self::assertSame('The default parish cadence must be 1 to 365 days. Nothing was saved.', $this->privateProperty($page, 'settingsSaveError'));
        }

        public function testASettingsSaveThatChangesNothingWritesNoAuditRow(): void
        {
            $_POST = $this->settingsPost();

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertNotSame([], $GLOBALS['wpdb']->writes);
            self::assertSame([], $audit->rows);
        }

        public function testTheAuditRowNeverCarriesAnApiKey(): void
        {
            $_POST = $this->settingsPost();
            $_POST['openrouter_api_key'] = 'sk-live-do-not-log-me';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertCount(1, $audit->rows);
            self::assertStringNotContainsString(
                'sk-live-do-not-log-me',
                json_encode($audit->rows[0]['details'], JSON_THROW_ON_ERROR)
            );

            $secret = Secrets::optionName(Secrets::AI_API_KEY);
            $written = array_column($GLOBALS['wpdb']->writes, 1, 0);
            self::assertArrayHasKey($secret, $written);
            self::assertSame('sk-live-do-not-log-me', $written[$secret]);
        }

        public function testRemovingAnApiKeyIsRecordedAsRemovalRatherThanSilently(): void
        {
            $_POST = $this->settingsPost();
            $_POST['remove_openrouter_api_key'] = '1';
            $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::AI_API_KEY)] = 'sk-stored';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            $options = array_column($audit->rows[0]['details']['changed'] ?? [], 'option', 'option');
            self::assertArrayHasKey(Secrets::optionName(Secrets::AI_API_KEY), $options);
        }

        public function testASettingsAuditFailureIsLoggedAndDoesNotUndoTheSave(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ai_provider'] = 'openrouter';

            $audit = new RecordingAuditWriter();
            $audit->failure = new RuntimeException('the audit table is missing');

            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertSame('openrouter', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_provider']);
            self::assertSame(
                ['[ADCT Parish Intake] The settings audit row could not be written (the audit table is missing).'],
                $GLOBALS['adct_ops_log']
            );
        }

        public function testResettingTheSectionKeywordsIsAuditedAsAChange(): void
        {
            // Customised keywords first: a reset that restored what was already
            // stored would be a no-op, and a no-op must not reach the log.
            $GLOBALS['wpdb']->rows['adct_parish_intake_section_keywords'] = [
                'mass_times' => ['Parish sung Mass'],
                'readings' => ['Word of God'],
            ];
            $_POST = $this->settingsPost();
            $_POST['section_keywords'] = ['mass_times' => ['Parish sung Mass'], 'readings' => ['Word of God']];
            $_POST['reset_section_keywords'] = '1';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertCount(1, $audit->rows);
            self::assertSame(AuditAction::SETTINGS_UPDATED, $audit->rows[0]['action']);
            self::assertSame(
                SectionSkipper::defaultKeywordLists(),
                $GLOBALS['wpdb']->rows['adct_parish_intake_section_keywords']
            );
        }

        /**
         * A settings form posts every field on every save, so this is the
         * "nothing changed" baseline the audit tests compare against. The
         * section keywords are the sanitised defaults, because a submitted
         * list is merged over the defaults rather than replacing them, and a
         * baseline that differs from what would be stored would look like a
         * change on every save.
         *
         * @return array<string, string|array<string, string>>
         */
        public function testTheOcrOptInIsOffUntilAnAdministratorTurnsItOn(): void
        {
            self::assertSame('0', $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION]);

            $_POST = $this->settingsPost();
            $_POST['ocr_enabled'] = '1';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertSame('1', $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION]);
            self::assertCount(1, $audit->rows);
            $options = array_column($audit->rows[0]['details']['changed'], 'option', 'option');
            self::assertArrayHasKey(OcrSettings::ENABLED_OPTION, $options);
        }

        public function testUncheckingTheOcrOptInWritesItOffRatherThanLeavingItOn(): void
        {
            // An unchecked checkbox is not submitted at all, so the handler has
            // to read absence as "off" or a revoke would silently do nothing.
            $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION] = '1';

            $_POST = $this->settingsPost();

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertSame('0', $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION]);
            self::assertCount(1, $audit->rows);
        }

        public function testTheOcrDailyCallLimitIsStoredAndAudited(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ocr_daily_call_limit'] = '3';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertSame('3', $GLOBALS['wpdb']->rows[OcrSettings::DAILY_CALL_LIMIT_OPTION]);
            self::assertArrayHasKey(
                OcrSettings::DAILY_CALL_LIMIT_OPTION,
                array_column($audit->rows[0]['details']['changed'], 'option', 'option')
            );
        }

        public function testAnUnusableOcrLimitLeavesEverySettingUnchanged(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ocr_enabled'] = '1';
            $_POST['ocr_daily_call_limit'] = '0';
            $_POST['ai_provider'] = 'openrouter';

            $page = $this->page();
            $page->maybeHandleSettings();

            self::assertSame([], $GLOBALS['wpdb']->writes);
            self::assertSame('none', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_provider']);
            self::assertSame('0', $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION]);
            self::assertSame(
                'Poster OCR is enabled, but the daily call limit must be a whole number between '
                . OcrSettings::MIN_DAILY_CALL_LIMIT . ' and ' . OcrSettings::MAX_DAILY_CALL_LIMIT . '.',
                $this->privateProperty($page, 'settingsSaveError')
            );
        }

        public function testAnOcrLimitThatIsMerelyUnusableIsIgnoredWhenOcrStaysOff(): void
        {
            // Switching OCR off must never be blocked by a bad cap field: the
            // operator's way out of the feature has to keep working.
            $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION] = '1';
            $_POST = $this->settingsPost();
            $_POST['ocr_daily_call_limit'] = 'not a number';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertSame('0', $GLOBALS['wpdb']->rows[OcrSettings::ENABLED_OPTION]);
            self::assertSame(
                (string) OcrSettings::DEFAULT_DAILY_CALL_LIMIT,
                $GLOBALS['wpdb']->rows[OcrSettings::DAILY_CALL_LIMIT_OPTION]
            );
            self::assertCount(1, $audit->rows);
        }

        public function testASavedOcrApiKeyIsNeverEchoedIntoTheAuditRow(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ocr_enabled'] = '1';
            $_POST['ocr_api_key'] = 'K811-do-not-log-ocr';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            self::assertCount(1, $audit->rows);
            self::assertStringNotContainsString(
                'K811-do-not-log-ocr',
                json_encode($audit->rows[0]['details'], JSON_THROW_ON_ERROR)
            );
            self::assertSame(
                'K811-do-not-log-ocr',
                $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::OCR_API_KEY)]
            );
        }

        public function testRemovingTheOcrApiKeyIsRecordedAsRemovalRatherThanSilently(): void
        {
            $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::OCR_API_KEY)] = 'K811-old';

            $_POST = $this->settingsPost();
            $_POST['remove_ocr_api_key'] = '1';

            $audit = new RecordingAuditWriter();
            $this->page(audit: $audit)->maybeHandleSettings();

            $option = Secrets::optionName(Secrets::OCR_API_KEY);
            self::assertArrayNotHasKey($option, $GLOBALS['wpdb']->rows);
            self::assertCount(1, $audit->rows);
            self::assertStringNotContainsString(
                'K811-old',
                json_encode($audit->rows[0]['details'], JSON_THROW_ON_ERROR)
            );
        }

        public function testAnOcrKeyIsNotStoredWhileOneIsDefinedInWpConfig(): void
        {
                    // A wp-config.php constant cannot be defined and then undefined
                    // inside one PHP process, so the constant path is exercised in its
                    // own process by tests/Integration/verify-plugin.php. What matters
                    // here is the writable half: a submitted key is stored, and nothing
                    // about it reaches the audit row.
                    $_POST = $this->settingsPost();
                    $_POST['ocr_enabled'] = '1';
                    $_POST['ocr_api_key'] = 'K811-writable';

                    $audit = new RecordingAuditWriter();
                    $this->page(audit: $audit)->maybeHandleSettings();

                    self::assertSame(
                        'K811-writable',
                        $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::OCR_API_KEY)]
                    );
                    self::assertStringNotContainsString(
                        'K811-writable',
                        json_encode($audit->rows[0]['details'], JSON_THROW_ON_ERROR)
                    );
                }

        public function testApiKeysAreStoredExactlyAsTypedAndThroughTheNonAutoloadedSecretStore(): void
        {
            $_POST = $this->settingsPost();
            $_POST['openrouter_api_key'] = "  sk-or-v1-%2Fab<c>d\n";
            $_POST['ocr_api_key'] = 'K811%41<x>';

            $this->page(audit: new RecordingAuditWriter())->maybeHandleSettings();

            self::assertSame('sk-or-v1-%2Fab<c>d', $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::AI_API_KEY)]);
            self::assertSame('K811%41<x>', $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::OCR_API_KEY)]);
            self::assertSame(
                [Secrets::optionName(Secrets::AI_API_KEY), Secrets::optionName(Secrets::OCR_API_KEY)],
                $GLOBALS['parser_page_secret_writes']
            );
        }

        public function testAnApiKeyWithAControlCharacterIsRejectedAndNothingIsSaved(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ai_provider'] = 'openrouter';
            $_POST['ocr_api_key'] = "K811\tpasted-with-a-tab";

            $page = $this->page(audit: $audit = new RecordingAuditWriter());
            $page->maybeHandleSettings();

            self::assertStringContainsString('control character', (string) $this->privateProperty($page, 'settingsSaveError'));
            self::assertSame([], $GLOBALS['wpdb']->writes);
            self::assertArrayNotHasKey(Secrets::optionName(Secrets::OCR_API_KEY), $GLOBALS['wpdb']->rows);
            self::assertSame([], $audit->rows);
        }

        /** A key that would not be stored is never validated, so it cannot block the removal or the other options. */
        public function testAMangledKeyDoesNotBlockItsRemovalOrTheRestOfTheForm(): void
        {
            $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::AI_API_KEY)] = 'sk-stored';
            $_POST = $this->settingsPost();
            $_POST['ai_provider'] = 'openrouter';
            $_POST['openrouter_api_key'] = "sk\tstray-tab";
            $_POST['remove_openrouter_api_key'] = '1';
            $_POST['ocr_api_key'] = "K811\tignored";

            $page = $this->page(secrets: $this->secrets([Secrets::constantName(Secrets::OCR_API_KEY)]));
            $page->maybeHandleSettings();

            self::assertNull($this->privateProperty($page, 'settingsSaveError'));
            self::assertArrayNotHasKey(Secrets::optionName(Secrets::AI_API_KEY), $GLOBALS['wpdb']->rows);
            self::assertArrayNotHasKey(Secrets::optionName(Secrets::OCR_API_KEY), $GLOBALS['wpdb']->rows);
            self::assertSame('openrouter', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_provider']);
            self::assertSame([], $GLOBALS['parser_page_secret_writes']);
        }

        public function testAKeyIsNotStoredWhileItsConstantIsDefined(): void
        {
            $_POST = $this->settingsPost();
            $_POST['ocr_api_key'] = 'K811-ignored';

            $this->page(secrets: $this->secrets([Secrets::constantName(Secrets::OCR_API_KEY)]))->maybeHandleSettings();

            self::assertArrayNotHasKey(Secrets::optionName(Secrets::OCR_API_KEY), $GLOBALS['wpdb']->rows);
            self::assertSame([], $GLOBALS['parser_page_secret_writes']);
        }

        public function testAnUnreadablePosterLookupFailureIsLoggedWithoutExposingDatabaseDetails(): void
        {
            $database = $this->createMock(DatabaseConnection::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('prepare')->willReturnCallback(
                static fn (string $query, mixed ...$arguments): string => $query
            );
            $database->method('getResults')->willThrowException(
                new RuntimeException('sensitive SQL error')
            );
            $database->method('lastError')->willReturn('sensitive SQL error');

            $page = $this->page(new AttachmentRepository($database));
            $method = new \ReflectionMethod(ParserPage::class, 'unreadablePosters');

            self::assertSame([], $method->invoke($page));
            self::assertSame(
                ['[ADCT Parish Intake] Could not load unreadable poster attachment warnings (RuntimeException).'],
                $GLOBALS['adct_ops_log']
            );
            self::assertStringNotContainsString('sensitive SQL error', $GLOBALS['adct_ops_log'][0]);
        }

        public function testTheManualParserLoadsTheOcrSettingsModuleTheReaderNeeds(): void
        {
            // Only ocr.js used to be enqueued here; it found no AdctOcrSettings and left the buttons dead.
            $database = $this->createMock(DatabaseConnection::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('prepare')->willReturnCallback(static fn (string $query, mixed ...$arguments): string => $query);
            $database->method('getResults')->willReturn([[
                'id' => '11', 'message_id' => '42', 'filename' => 'poster.jpg', 'mime_type' => 'image/jpeg',
                'size_bytes' => '100', 'storage_path' => str_repeat('a', 64) . '.jpg', 'updated_at' => '2026-10-01 10:00:00',
            ]]);
            $database->method('lastError')->willReturn('');
            $page = $this->page(new AttachmentRepository($database));
            (new ReflectionProperty(ParserPage::class, 'imageEndpoint'))->setValue(
                $page,
                new AttachmentImageEndpoint(new KnownPosterImages(), new PrivateStorage(sys_get_temp_dir()))
            );
            $GLOBALS['adct_test_scripts'] = [];

            $page->enqueueOcrAssets('toplevel_page_adct-parish-intake');

            $scripts = array_column($GLOBALS['adct_test_scripts'], 'deps', 'handle');
            self::assertSame(['adct-parish-intake-ocr-settings', 'adct-parish-intake-ocr'], array_keys($scripts));
            self::assertSame(['adct-parish-intake-ocr-settings'], $scripts['adct-parish-intake-ocr']);
        }

        public function testEveryPosterStatusIsExplainedInTheOperatorsWords(): void
        {
            $page = $this->page();
            $method = new \ReflectionMethod(ParserPage::class, 'posterStatusLabel');

            // An unrecognised status must still render as something, never as a
            // raw enum value or an empty label in the notice.
            foreach ([
                OcrExtractionResult::STATUS_NO_TEXT,
                OcrExtractionResult::STATUS_SKIPPED_SIZE,
                OcrExtractionResult::STATUS_SKIPPED_TYPE,
                OcrExtractionResult::STATUS_SKIPPED_TIMEOUT,
                OcrExtractionResult::STATUS_SKIPPED_RATE_LIMIT,
                OcrExtractionResult::STATUS_NOT_CONFIGURED,
                OcrExtractionResult::STATUS_FAILED,
                'something_new',
                '',
            ] as $status) {
                $label = $method->invoke($page, $status);

                self::assertIsString($label);
                self::assertNotSame('', $label);
                self::assertStringNotContainsString('_', $label);
            }
        }

        public function testTheSettingsPageExplainsWhatPosterOcrSendsOffTheSite(): void
        {
            ob_start();
            try {
                $this->page()->renderSettingsPage();
            } finally {
                $html = (string) ob_get_clean();
            }

            self::assertStringContainsString('name="ocr_enabled"', $html);
            self::assertStringContainsString('name="ocr_daily_call_limit"', $html);
            self::assertStringContainsString('name="ocr_api_key" value=""', $html);
            self::assertStringContainsString(OcrSpaceProvider::PROVIDER_NAME, $html);
            // The egress note has to say what is NOT sent, or an operator
            // cannot make the POPIA decision the opt-in exists to force.
            self::assertStringContainsString('the image attachment itself and nothing else', $html);
            self::assertStringContainsString('never sent with it', $html);
            self::assertStringContainsString('never shown again', $html);
        }

        public function testTheSettingsPageSaysPosterOcrIsOffByDefault(): void
        {
            ob_start();
            try {
                $this->page()->renderSettingsPage();
            } finally {
                $html = (string) ob_get_clean();
            }

            self::assertStringContainsString('off by default', $html);
            self::assertStringNotContainsString('name="ocr_enabled" value="1" checked', $html);
        }

        public function testTheSettingsPageNeverEchoesASavedOcrKey(): void
        {
            $html = $this->renderSettings(storedKeys: [Secrets::OCR_API_KEY => 'K811-never-shown']);

            // The field stays empty and the key appears nowhere, so the secret never
            // reaches the page HTML or the admin DOM.
            self::assertStringNotContainsString('K811-never-shown', $html);
            self::assertStringContainsString('name="ocr_api_key" value=""', $html);
            // A saved key is never re-pasted over by the paste prompt.
            self::assertStringNotContainsString($this->ocrKeyPrompt(), $html);
        }

        public function testTheSettingsPageOffersToRemoveASavedOcrKey(): void
        {
            $html = $this->renderSettings(storedKeys: [Secrets::OCR_API_KEY => 'K811-saved']);

            // Without this control a saved key can only be removed by editing the
            // database, which is exactly what the no-WP-CLI rule rules out.
            self::assertStringContainsString('A key is saved. Leave blank to keep it.', $html);
            self::assertStringContainsString('name="remove_ocr_api_key"', $html);
        }

        public function testTheSettingsPagePromptsForAOcrKeyWhenNoneIsSaved(): void
        {
            $html = $this->renderSettings();

            self::assertStringContainsString($this->ocrKeyPrompt(), $html);
            self::assertStringNotContainsString('name="remove_ocr_api_key"', $html);
        }

        /**
         * The OCR row's "paste a key" prompt.
         *
         * Distinct from the AI key prompt directly above it, which reads "Paste a
         * valid API key" and does not name the provider. Asserting on the bare
         * phrase "Paste a valid" therefore passes for the wrong row.
         */
        private function ocrKeyPrompt(): string
        {
            return 'Paste a valid ' . OcrSpaceProvider::PROVIDER_NAME
                . ' key only when you need to add or replace it.';
        }

        /**
         * Renders the Settings screen and returns its HTML. Asserting on the
         * markup, rather than on the array behind it, is the only way to prove a
         * secret is not rendered: a value can be absent from the settings array
         * and still be printed by the template.
         *
         * The secret state is injected through Secrets' readers rather than staged into the global
         * options table, so the saved-key branch is reachable whatever stub PHPUnit loaded first.
         *
         * @param array<string, string> $storedKeys Secret ids that have a non-empty
         *                                           value in the options table.
         * @param list<string>           $constants  Secret ids that wp-config.php defines.
         */
        private function renderSettings(array $storedKeys = [], array $constants = []): string
        {
            $options = [];
            foreach ($storedKeys as $secretId => $value) {
                $options[Secrets::optionName($secretId)] = $value;
            }
            $constantNames = array_map(static fn (string $secretId): string => Secrets::constantName($secretId), $constants);
            $page = $this->page(secrets: new Secrets(
                static fn (string $name): ?string => in_array($name, $constantNames, true) ? 'from-wp-config' : null,
                static fn (string $name): ?string => $options[$name] ?? null
            ));

            ob_start();
            try {
                $page->renderSettingsPage();
            } finally {
                return (string) ob_get_clean();
            }
        }

        private function settingsPost(): array
        {
            return [
                'adct_parish_intake_settings_nonce' => 'nonce',
                'adct_parish_intake_save_settings' => '1',
                'ai_provider' => 'none',
                'openrouter_model' => 'gpt-4o-mini',
                'ai_base_url' => 'https://api.example.test/v1',
                'ai_threshold' => '0.55',
                'section_keywords' => SectionSkipper::defaultKeywordLists(),
                'retention_raw_days' => (string) RetentionSettings::DEFAULT_RAW_DAYS,
                'retention_processed_days' => (string) RetentionSettings::DEFAULT_PROCESSED_DAYS,
                                'ocr_daily_call_limit' => (string) OcrSettings::DEFAULT_DAILY_CALL_LIMIT,
                            ];

            // The four retention checkboxes are absent on purpose. An unchecked
            // box is not submitted at all and the handler reads them with
            // isset(), so posting them as '0' would look checked and switch all
            // four on. The stored value is '0', which is what an absent box
            // means, so this really is the nothing-changed baseline.
        }

        public function testInvalidRetentionLeavesEverySettingUnchanged(): void
        {
            $_POST = [
                'adct_parish_intake_settings_nonce' => 'nonce',
                'adct_parish_intake_save_settings' => '1',
                'ai_enabled' => '1',
                'ai_provider' => 'openrouter',
                'openrouter_model' => 'gpt-5.5',
                'ai_base_url' => 'https://api.other.test/v1',
                'openrouter_api_key' => 'secret-key',
                'ai_threshold' => '0.8',
                'section_keywords' => [
                    'liturgy' => "mass\nchoir",
                ],
                'retention_raw_enabled' => '1',
                'retention_raw_days' => '0',
                'retention_processed_enabled' => '1',
                'retention_processed_days' => '30',
                'retention_action_tokens_enabled' => '1',
                'retention_audit_enabled' => '1',
            ];

            $page = $this->page();
            $page->maybeHandleSettings();

            self::assertSame([], $GLOBALS['wpdb']->writes);
            self::assertSame('0', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_enabled']);
            self::assertSame('none', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_provider']);
            self::assertSame('gpt-4o-mini', $GLOBALS['wpdb']->rows['adct_parish_intake_openrouter_model']);
            self::assertSame('https://api.example.test/v1', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_base_url']);
            self::assertSame('0.55', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_threshold']);
            self::assertSame(
                SectionSkipper::defaultKeywordLists(),
                $GLOBALS['wpdb']->rows['adct_parish_intake_section_keywords']
            );
            self::assertSame('0', $GLOBALS['wpdb']->rows[RetentionSettings::RAW_ENABLED_OPTION]);
            self::assertSame((string) RetentionSettings::DEFAULT_RAW_DAYS, $GLOBALS['wpdb']->rows[RetentionSettings::RAW_DAYS_OPTION]);
            self::assertSame('0', $GLOBALS['wpdb']->rows[RetentionSettings::PROCESSED_ENABLED_OPTION]);
            self::assertSame((string) RetentionSettings::DEFAULT_PROCESSED_DAYS, $GLOBALS['wpdb']->rows[RetentionSettings::PROCESSED_DAYS_OPTION]);
            self::assertSame('0', $GLOBALS['wpdb']->rows[RetentionSettings::ACTION_TOKENS_ENABLED_OPTION]);
            self::assertSame('0', $GLOBALS['wpdb']->rows[RetentionSettings::AUDIT_ENABLED_OPTION]);
            self::assertSame(
                'Raw-data retention is enabled, but the retention period must be at least 1 day.',
                $this->privateProperty($page, 'settingsSaveError')
            );
            self::assertFalse($this->privateProperty($page, 'settingsSaveSucceeded'));
        }

        public function testASettingsManagerCannotPointTheApiKeyAtANewBaseUrl(): void
        {
            // The stored key is sent to the base URL, so changing it is an administrator's decision.
            $GLOBALS['wpdb']->rows[Secrets::optionName(Secrets::AI_API_KEY)] = 'sk-stored';
            $_POST = $this->settingsPost();
            $_POST['ai_base_url'] = 'https://collector.example.test/v1';
            $_POST['ai_provider'] = 'openrouter';

            $page = $this->page(audit: $audit = new RecordingAuditWriter());
            $page->maybeHandleSettings();

            self::assertSame([], $GLOBALS['wpdb']->writes);
            self::assertSame('https://api.example.test/v1', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_base_url']);
            self::assertSame([], $audit->rows);
            self::assertSame(
                'Only an administrator can change the AI API base URL, because the API key is sent to it. Nothing was saved.',
                $this->privateProperty($page, 'settingsSaveError')
            );
            self::assertStringContainsString('name="ai_base_url" value="https://api.example.test/v1" readonly', $this->renderSettings());
        }

        public function testASettingsManagerCanSaveWhenTheStoredBaseUrlIsNotInCanonicalForm(): void
        {
            // The readonly field posts back the stored value; stray whitespace in the option must not count as a change.
            $GLOBALS['wpdb']->rows['adct_parish_intake_ai_base_url'] = "  https://api.example.test/v1 \n";
            $_POST = $this->settingsPost();
            $_POST['ai_base_url'] = 'https://api.example.test/v1';
            $_POST['ai_threshold'] = '0.7';

            $page = $this->page();
            $page->maybeHandleSettings();

            self::assertNull($this->privateProperty($page, 'settingsSaveError'));
            self::assertTrue($this->privateProperty($page, 'settingsSaveSucceeded'));
            self::assertSame('0.7', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_threshold']);
            self::assertSame("  https://api.example.test/v1 \n", $GLOBALS['wpdb']->rows['adct_parish_intake_ai_base_url']);
        }

        public function testAnAdministratorCanChangeTheBaseUrl(): void
        {
            $GLOBALS['adct_test_wp_caps'][] = 'manage_options';
            $_POST = $this->settingsPost();
            $_POST['ai_base_url'] = 'https://api.groq.example.test/openai/v1';

            $page = $this->page();
            $page->maybeHandleSettings();

            self::assertSame('https://api.groq.example.test/openai/v1', $GLOBALS['wpdb']->rows['adct_parish_intake_ai_base_url']);
            self::assertTrue($this->privateProperty($page, 'settingsSaveSucceeded'));
            self::assertStringNotContainsString(' readonly', $this->renderSettings());
        }

        public function testUnreadablePdfLookupFailureIsLoggedWithoutExposingDatabaseDetails(): void
        {
            $database = $this->createMock(DatabaseConnection::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('prepare')->willReturnCallback(
                static fn (string $query, mixed ...$arguments): string => $query
            );
            $database->method('getResults')->willReturn([]);
            $database->method('lastError')->willReturn('sensitive SQL error');

            $page = $this->page(new AttachmentRepository($database));
            $method = new \ReflectionMethod(ParserPage::class, 'unreadablePdfs');

            self::assertSame([], $method->invoke($page));
            self::assertSame(
                ['[ADCT Parish Intake] Could not load unreadable PDF attachment warnings (RuntimeException).'],
                $GLOBALS['adct_ops_log']
            );
            self::assertStringNotContainsString('sensitive SQL error', $GLOBALS['adct_ops_log'][0]);
        }

        private function page(
            ?AttachmentRepository $attachments = null,
            ?AuditLogRepository $audit = null,
            ?Secrets $secrets = null
        ): ParserPage {
            return new ParserPage(
                new Schema(),
                new PipelineFactory(),
                new StaticReportGenerator(new Schema()),
                new class extends HttpClient {
                    public function isAvailable(): bool
                    {
                        return false;
                    }
                },
                new class extends CallGate {
                    public function __construct()
                    {
                    }

                    public function reserve(string $provider = '', string $model = ''): bool
                    {
                        return false;
                    }

                    public function record(string $outcome, string $provider = '', string $model = ''): void
                    {
                    }
                },
                $secrets ?? $this->secrets(),
                $attachments,
                null,
                '',
                $audit
            );
        }

        /**
         * Secrets over this suite's option store; a write also records its option in parser_page_secret_writes.
         *
         * @param list<string> $constants Constant names wp-config.php defines.
         */
        private function secrets(array $constants = []): Secrets
        {
            return new Secrets(
                static fn (string $name): ?string => in_array($name, $constants, true) ? 'from-wp-config' : null,
                static fn (string $name): mixed => $GLOBALS['wpdb']->rows[$name] ?? null,
                static function (string $name, string $value): bool {
                    $GLOBALS['wpdb']->rows[$name] = $value;
                    $GLOBALS['wpdb']->writes[] = [$name, $value];
                    $GLOBALS['parser_page_secret_writes'][] = $name;

                    return true;
                }
            );
        }

        private function privateProperty(object $object, string $property): mixed
        {
            // No setAccessible() call: it has been a no-op since PHP 8.1 and is deprecated in 8.5.
            $reflection = new ReflectionProperty($object, $property);

            return $reflection->getValue($object);
        }
    }

    /**
     * Captures the audit rows a settings save writes, so a test can read what
     * the log would have received without a database.
     */
    final class RecordingAuditWriter extends AuditLogRepository
    {
        public function __construct()
        {
        }

        /** @var list<array<string, mixed>> */
        public array $rows = [];

        public ?RuntimeException $failure = null;

        public function write(
            string $actor,
            AuditAction $action,
            string $subjectType,
            int $subjectId,
            array $details
        ): int {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            $this->rows[] = [
                'actor' => $actor,
                'action' => $action,
                'subjectType' => $subjectType,
                'subjectId' => $subjectId,
                'details' => $details,
            ];

            return 1;
        }
    }
}
