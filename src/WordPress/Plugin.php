<?php

namespace ADCT\ParishIntake\WordPress;

use ADCT\ParishIntake\Core\Parsing\SectionSkipper;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\WordPress\Ai\OpenAiCompatibleProvider;
use ADCT\ParishIntake\WordPress\Jobs\OcrSettings;
use ADCT\ParishIntake\WordPress\Mail\WordPressTestModeSettings;

/** Entry point: boots the Context once and registers the feature modules. */
final class Plugin
{
    private static ?Context $context = null;

    public static function boot(string $pluginFile): void
    {
        if (self::$context !== null) {
            return;
        }

        self::$context = new Context($pluginFile);

        foreach ([new LegacyModule()] as $module) {
            $module->register(self::$context);
        }
    }

    public static function context(): Context
    {
        return self::$context ?? throw new \RuntimeException('The Parish Intake plugin has not been booted.');
    }

    /** Runs from the activation hook, so it must not depend on boot(). */
    public static function activate(): void
    {
        if (! function_exists('add_option')) {
            return;
        }

        add_option('adct_parish_intake_ai_enabled', '0');
        add_option('adct_parish_intake_ai_provider', 'none');
        add_option('adct_parish_intake_openrouter_model', OpenAiCompatibleProvider::FREE_MODEL);
        add_option('adct_parish_intake_ai_base_url', OpenAiCompatibleProvider::DEFAULT_URL);
        add_option('adct_parish_intake_ai_threshold', '0.55');
        // Poster OCR sends images off-site, so it ships off until an administrator opts in.
        add_option(OcrSettings::ENABLED_OPTION, '0');
        add_option(OcrSettings::DAILY_CALL_LIMIT_OPTION, (string) OcrSettings::DEFAULT_DAILY_CALL_LIMIT);
        add_option(
            'adct_parish_intake_confidence_threshold',
            (string) ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD
        );
        add_option(
            'adct_parish_intake_field_confidence_threshold',
            (string) ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD
        );
        add_option('adct_parish_intake_section_keywords', SectionSkipper::defaultKeywordLists());
        add_option(
            WordPressTestModeSettings::TEST_MODE_OPTION,
            WordPressTestModeSettings::MODE_DISABLED,
            '',
            false
        );
        add_option(WordPressTestModeSettings::ALLOWLIST_OPTION, [], '', false);

        $context = self::$context ?? new Context(dirname(__DIR__, 2) . '/adct-parish-intake.php');
        $context->roleInstaller()->install();
        $context->schema()->install();
        $context->schemaInstaller()->run();
        $context->eventPostType()->activate();
    }

    public static function deactivate(): void
    {
        if (self::$context === null) {
            return;
        }

        try {
            self::$context->jobScheduler()->clearScheduledEvents();
        } catch (\Throwable $failure) {
            error_log(
                '[ADCT Parish Intake] Could not clear scheduled job hooks during deactivation ('
                . get_class($failure) . ').'
            );
        }
    }
}
