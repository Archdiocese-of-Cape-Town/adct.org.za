<?php

namespace ADCT\ParishIntake;

use ADCT\ParishIntake\Core\Parsing\SectionSkipper;
use ADCT\ParishIntake\Directory\DirectoryModule;
use ADCT\ParishIntake\Infra\InfraModule;
use ADCT\ParishIntake\Intake\IntakeModule;
use ADCT\ParishIntake\Ops\OpsModule;
use ADCT\ParishIntake\Public\PublicModule;
use ADCT\ParishIntake\Publish\PublishModule;
use ADCT\ParishIntake\Review\ReviewModule;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
use ADCT\ParishIntake\Intake\Ocr\OcrSettings;
use ADCT\ParishIntake\Intake\Ai\OpenAiCompatibleProvider;

/**
 * Entry point: boots the Context once and registers the feature modules.
 * Module order matters only where two features share a hook and priority: admin_notices and
 * admin_enqueue_scripts (Publish, Review, then Ops) and init 10 (Public, then Infra's scheduler).
 */
final class Plugin
{
    private static ?Context $context = null;

    public static function boot(string $pluginFile): void
    {
        if (self::$context !== null) {
            return;
        }

        self::$context = new Context($pluginFile);

        // Bare PHP (the release check) loads the plugin with no hook API.
        if (! function_exists('add_action')) {
            return;
        }

        foreach ([
            new PublicModule(),
            new PublishModule(),
            new ReviewModule(),
            new IntakeModule(),
            new DirectoryModule(),
            new OpsModule(),
            new InfraModule(),
        ] as $module) {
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
            TestModeSettings::TEST_MODE_OPTION,
            TestModeSettings::MODE_DISABLED,
            '',
            false
        );
        add_option(TestModeSettings::ALLOWLIST_OPTION, [], '', false);

        $context = self::$context ?? new Context(dirname(__DIR__) . '/adct-parish-intake.php');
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
