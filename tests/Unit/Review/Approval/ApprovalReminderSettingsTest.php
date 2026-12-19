<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval {
    if (! function_exists(__NAMESPACE__ . '\\get_option')) {
        /** Only ApprovalReminderSettings::fromOptions() reads options in this namespace. */
        function get_option(string $option, mixed $default = false): mixed
        {
            return $GLOBALS['adct_test_reminder_options'][$option] ?? $default;
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Review\Approval {
    use ADCT\ParishIntake\Review\Approval\ApprovalReminderSettings;
    use InvalidArgumentException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class ApprovalReminderSettingsTest extends TestCase
    {
        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_reminder_options']);
        }

        public function testDefaultsRemindAfterThreeDays(): void
        {
            $settings = new ApprovalReminderSettings();

            self::assertTrue($settings->enabled);
            self::assertSame(3, $settings->days);
        }

        #[DataProvider('outOfRangeDays')]
        public function testDaysOutsideTheSupportedRangeAreRejected(int $days): void
        {
            $this->expectException(InvalidArgumentException::class);

            new ApprovalReminderSettings(true, $days);
        }

        public static function outOfRangeDays(): iterable
        {
            yield 'zero days' => [0];
            yield 'negative days' => [-1];
            yield 'beyond a year' => [366];
        }

        public function testTheUpperBoundIsAccepted(): void
        {
            self::assertSame(365, (new ApprovalReminderSettings(true, 365))->days);
        }

        public function testUnsetOptionsEnableRemindersAfterTheDefaultPeriod(): void
        {
            $settings = ApprovalReminderSettings::fromOptions();

            self::assertTrue($settings->enabled);
            self::assertSame(ApprovalReminderSettings::DEFAULT_DAYS, $settings->days);
        }

        #[DataProvider('storedOptions')]
        public function testStoredSwitchAndPeriodAreHonoured(string $enabled, bool $expected): void
        {
            $GLOBALS['adct_test_reminder_options'] = [
                ApprovalReminderSettings::ENABLED_OPTION => $enabled,
                ApprovalReminderSettings::DAYS_OPTION => '7',
            ];

            $settings = ApprovalReminderSettings::fromOptions();

            self::assertSame($expected, $settings->enabled);
            self::assertSame(7, $settings->days);
        }

        public static function storedOptions(): iterable
        {
            yield 'switched on' => ['1', true];
            yield 'switched off' => ['0', false];
        }

        #[DataProvider('unusablePeriodCases')]
        public function testAnUnusableStoredPeriodDisablesRemindersRatherThanThrowing(string $stored): void
        {
            $GLOBALS['adct_test_reminder_options'] = [
                ApprovalReminderSettings::ENABLED_OPTION => '1',
                ApprovalReminderSettings::DAYS_OPTION => $stored,
            ];

            $settings = ApprovalReminderSettings::fromOptions();

            self::assertFalse($settings->enabled);
            self::assertSame(ApprovalReminderSettings::DEFAULT_DAYS, $settings->days);
        }

        public static function unusablePeriodCases(): iterable
        {
            yield 'not a number' => ['later'];
            yield 'zero' => ['0'];
            yield 'negative' => ['-3'];
            yield 'above the maximum' => ['366'];
            yield 'an empty string' => [''];
        }
    }
}
