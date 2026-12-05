<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Mail {

    require_once __DIR__ . '/../../../Support/MailQueueWordPressStubs.php';

    use ADCT\ParishIntake\Infra\Mail\MailQueueWordPressFixture;
    use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class TestModeSettingsTest extends TestCase
    {
        protected function setUp(): void
        {
            MailQueueWordPressFixture::reset();
        }

        public function testMissingOptionsUseTheProductionOffDefault(): void
        {
            $settings = TestModeSettings::current();

            self::assertFalse($settings->isEnabled());
            self::assertNull($settings->configurationError());
            self::assertTrue($settings->allowsRecipient('anyone@example.test'));
        }

        public function testEnabledModeWithAnEmptyAllowlistBlocksEveryRecipientAndReportsAnError(): void
        {
            $settings = TestModeSettings::fromValues(TestModeSettings::MODE_ENABLED, []);

            self::assertTrue($settings->isEnabled());
            self::assertFalse($settings->allowsRecipient('allowed@example.test'));
            self::assertNotEmpty($settings->configurationError());
        }

        /**
         * @return iterable<string, array{mixed, mixed}>
         */
        public static function invalidSettings(): iterable
        {
            yield 'mode with trailing space' => ['enabled ', ['allowed@example.test']];
            yield 'entry that is not an address' => [TestModeSettings::MODE_DISABLED, ['not-an-email']];
            yield 'domain with an empty label' => [TestModeSettings::MODE_ENABLED, ['approved@example.test', '@example..test']];
            yield 'non-string entry' => [TestModeSettings::MODE_ENABLED, [42]];
            yield 'allow-list that is not a list' => [TestModeSettings::MODE_ENABLED, ['a' => 'allowed@example.test']];
        }

        #[DataProvider('invalidSettings')]
        public function testInvalidModeAndAllowlistValuesFailClosedForEveryRecipient(mixed $mode, mixed $allowlist): void
        {
            $settings = TestModeSettings::fromValues($mode, $allowlist);

            self::assertFalse($settings->allowsRecipient('allowed@example.test'));
            self::assertNotEmpty($settings->configurationError());
        }

        public function testExactAddressesMatchCaseInsensitivelyAndDomainsMatchExactly(): void
        {
            $settings = TestModeSettings::fromValues(
                TestModeSettings::MODE_ENABLED,
                ['Approved@Example.test', '@qa.example.test']
            );

            self::assertNull($settings->configurationError());
            self::assertTrue($settings->allowsRecipient('approved@example.test'));
            self::assertTrue($settings->allowsRecipient('tester@qa.example.test'));
            self::assertFalse($settings->allowsRecipient('parish@example.test'));
            self::assertFalse($settings->allowsRecipient('tester@sub.qa.example.test'));
            self::assertFalse($settings->allowsRecipient('tester@notqa.example.test'));
            self::assertSame(['Approved@Example.test', '@qa.example.test'], $settings->allowlistForDisplay());
        }

        public function testCurrentReadsTheStoredOptions(): void
        {
            MailQueueWordPressFixture::$options = [
                TestModeSettings::TEST_MODE_OPTION => TestModeSettings::MODE_ENABLED,
                TestModeSettings::ALLOWLIST_OPTION => ['allowed@example.test'],
            ];

            self::assertFalse(TestModeSettings::current()->allowsRecipient('queued@example.test'));
            self::assertTrue(TestModeSettings::current()->allowsRecipient('allowed@example.test'));
        }
    }
}
