<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Settings {
    /*
     * The option functions Secrets' default writer calls, recording the autoload flag it passes.
     */
    if (! function_exists('ADCT\ParishIntake\Infra\Settings\update_option')) {
        function update_option(string $option, mixed $value, mixed $autoload = null): bool
        {
            $changed = (SecretsOptionsFixture::$options[$option] ?? null) !== $value;
            SecretsOptionsFixture::$options[$option] = $value;
            SecretsOptionsFixture::$autoload[$option] = $autoload;

            return $changed;
        }

        function get_option(string $option, mixed $default = false): mixed
        {
            return SecretsOptionsFixture::$options[$option] ?? $default;
        }

        function wp_set_option_autoload(string $option, bool $autoload): bool
        {
            SecretsOptionsFixture::$autoload[$option] = $autoload;

            return true;
        }
    }

    final class SecretsOptionsFixture
    {
        /** @var array<string, mixed> */
        public static array $options = [];

        /** @var array<string, mixed> */
        public static array $autoload = [];
    }
}

namespace {
    // WordPress 6.4+ bulk autoload setter, recording into the same fixture.
    if (! function_exists('wp_set_option_autoload_values')) {
        /** @param array<string, bool> $options */
        function wp_set_option_autoload_values(array $options): array
        {
            foreach ($options as $option => $autoload) {
                \ADCT\ParishIntake\Infra\Settings\SecretsOptionsFixture::$autoload[$option] = $autoload;
            }

            return array_fill_keys(array_keys($options), true);
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Settings {

    use ADCT\ParishIntake\Infra\Settings\Secrets;
    use ADCT\ParishIntake\Infra\Settings\SecretsOptionsFixture;
    use InvalidArgumentException;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class SecretsTest extends TestCase
    {
        protected function setUp(): void
        {
            SecretsOptionsFixture::$options = [];
            SecretsOptionsFixture::$autoload = [];
        }

        public function testNonEmptyConstantTakesPrecedenceOverStoredOption(): void
        {
            $secrets = $this->secrets(
                ['ADCT_PI_AI_API_KEY' => ' constant-key '],
                ['adct_parish_intake_openrouter_api_key' => 'stored-key']
            );

            self::assertSame('constant-key', $secrets->resolve(Secrets::AI_API_KEY));
            self::assertTrue($secrets->isConstantConfigured(Secrets::AI_API_KEY));
        }

        public function testEmptyOrNonStringConstantsFallBackToTheOptionAndThenToEmpty(): void
        {
            $secrets = $this->secrets(
                ['ADCT_PI_AI_API_KEY' => '   ', 'ADCT_PI_OCR_API_KEY' => 123],
                ['adct_parish_intake_openrouter_api_key' => 'stored-key', 'adct_parish_intake_ocr_api_key' => ['x']]
            );

            self::assertSame('stored-key', $secrets->resolve(Secrets::AI_API_KEY));
            self::assertSame('', $secrets->resolve(Secrets::OCR_API_KEY));
            self::assertFalse($secrets->isConstantConfigured(Secrets::OCR_API_KEY));
            self::assertFalse($secrets->hasStoredOption(Secrets::OCR_API_KEY));
        }

        public function testSecretValuesDoNotAppearInDebugOrJsonOutput(): void
        {
            $secret = 'sk-test-DO-NOT-ECHO-123';
            $secrets = new Secrets(static fn (): string => $secret, static fn (): string => $secret);

            ob_start();
            var_dump($secrets);
            $debugOutput = (string) ob_get_clean();

            self::assertStringNotContainsString($secret, $debugOutput);
            self::assertStringNotContainsString($secret, print_r($secrets, true));
            self::assertSame('{}', json_encode($secrets, JSON_THROW_ON_ERROR));
        }

        public function testRegistryNamesKnownSecretsAndPerMailboxImapPasswords(): void
        {
            self::assertSame('ADCT_PI_AI_API_KEY', Secrets::constantName(Secrets::AI_API_KEY));
            self::assertSame('ADCT_PI_IMAP_PASSWORD', Secrets::constantName(Secrets::IMAP_PASSWORD));
            self::assertSame('ADCT_PI_OCR_API_KEY', Secrets::constantName(Secrets::OCR_API_KEY));
            self::assertSame('ADCT_PI_IMAP_PASSWORD_CENTRAL_OFFICE', Secrets::constantName(Secrets::IMAP_PASSWORD, 'central-office'));
            self::assertSame(
                'adct_parish_intake_imap_password_central_office',
                Secrets::optionName(Secrets::IMAP_PASSWORD, 'central-office')
            );
        }

        /**
         * @return iterable<string, array{string, ?string}>
         */
        public static function invalidNames(): iterable
        {
            yield 'mailbox slug with a space' => [Secrets::IMAP_PASSWORD, 'central office'];
            yield 'unknown secret' => ['unknown_secret', null];
            yield 'scope on a global key' => [Secrets::AI_API_KEY, 'mailbox-4'];
        }

        #[DataProvider('invalidNames')]
        public function testInvalidNamesAreRejected(string $secretId, ?string $scope): void
        {
            $this->expectException(InvalidArgumentException::class);

            Secrets::constantName($secretId, $scope);
        }

        public function testMailboxConstantTakesPrecedenceOverItsStoredPassword(): void
        {
            $secrets = $this->secrets(
                ['ADCT_PI_IMAP_PASSWORD_MAILBOX_4' => 'mailbox-constant', 'ADCT_PI_IMAP_PASSWORD' => 'default-constant'],
                ['adct_parish_intake_imap_password_mailbox_4' => 'stored-password']
            );

            self::assertSame('mailbox-constant', $secrets->resolve(Secrets::IMAP_PASSWORD, 'mailbox-4'));
            self::assertSame('ADCT_PI_IMAP_PASSWORD_MAILBOX_4', $secrets->configuredConstantName(Secrets::IMAP_PASSWORD, 'mailbox-4'));
        }

        public function testTheSharedMailboxConstantIsIgnoredUntilAnAdministratorApprovesTheAccount(): void
        {
            $fingerprint = hash('sha256', 'imap.example.test' . "\0" . 'intake@example.test');
            $options = ['adct_parish_intake_imap_password_mailbox_4' => 'stored-password'];
            $secrets = $this->secrets(['ADCT_PI_IMAP_PASSWORD' => 'default-constant'], $options);

            self::assertTrue($secrets->isSharedMailboxPasswordDefined());
            self::assertSame('stored-password', $secrets->resolveMailboxPassword('mailbox-4', $fingerprint));
            self::assertNull($secrets->mailboxConstantName('mailbox-4', $fingerprint));
            // The generic lookup never falls back to the shared constant for a mailbox.
            self::assertSame('stored-password', $secrets->resolve(Secrets::IMAP_PASSWORD, 'mailbox-4'));
            self::assertNull($secrets->configuredConstantName(Secrets::IMAP_PASSWORD, 'mailbox-4'));

            $options['adct_parish_intake_imap_shared_approval_mailbox_4'] = $fingerprint;
            $approved = $this->secrets(['ADCT_PI_IMAP_PASSWORD' => 'default-constant'], $options);

            self::assertSame('default-constant', $approved->resolveMailboxPassword('mailbox-4', $fingerprint));
            self::assertSame('ADCT_PI_IMAP_PASSWORD', $approved->mailboxConstantName('mailbox-4', $fingerprint));

            $otherHost = hash('sha256', 'imap.other.test' . "\0" . 'intake@example.test');
            self::assertSame('stored-password', $approved->resolveMailboxPassword('mailbox-4', $otherHost));
        }

        public function testAMailboxsOwnConstantNeedsNoApproval(): void
        {
            $secrets = $this->secrets(
                ['ADCT_PI_IMAP_PASSWORD_MAILBOX_4' => 'mailbox-constant', 'ADCT_PI_IMAP_PASSWORD' => 'default-constant'],
                []
            );

            self::assertSame('mailbox-constant', $secrets->resolveMailboxPassword('mailbox-4', str_repeat('a', 64)));
        }

        public function testApprovalAndForgettingWriteTheMailboxScopedOptions(): void
        {
            $writes = [];
            $deletes = [];
            $secrets = new Secrets(
                null,
                null,
                static function (string $option, string $value) use (&$writes): bool {
                    $writes[$option] = $value;

                    return true;
                },
                static function (string $option) use (&$deletes): bool {
                    $deletes[] = $option;

                    return true;
                }
            );

            self::assertTrue($secrets->approveSharedMailboxPassword('mailbox-4', str_repeat('b', 64)));
            self::assertTrue($secrets->revokeSharedMailboxPassword('mailbox-4'));
            self::assertTrue($secrets->forgetMailboxPassword('mailbox-4'));

            self::assertSame(['adct_parish_intake_imap_shared_approval_mailbox_4' => str_repeat('b', 64)], $writes);
            self::assertSame([
                'adct_parish_intake_imap_shared_approval_mailbox_4',
                'adct_parish_intake_imap_password_mailbox_4',
            ], $deletes);

            $this->expectException(InvalidArgumentException::class);
            $secrets->approveSharedMailboxPassword('mailbox-4', 'not-a-fingerprint');
        }

        public function testStoredMailboxPasswordIsUsedWhenNoConstantIsConfigured(): void
        {
            $secrets = $this->secrets([], ['adct_parish_intake_imap_password_mailbox_4' => 'stored-password']);

            self::assertSame('stored-password', $secrets->resolve(Secrets::IMAP_PASSWORD, 'mailbox-4'));
            self::assertNull($secrets->configuredConstantName(Secrets::IMAP_PASSWORD, 'mailbox-4'));
            self::assertTrue($secrets->hasStoredOption(Secrets::IMAP_PASSWORD, 'mailbox-4'));
        }

        public function testStoreKeepsTheValueExactlyAsTypedApartFromSurroundingWhitespace(): void
        {
            $writes = [];
            $secrets = new Secrets(null, null, static function (string $option, string $value) use (&$writes): bool {
                $writes[$option] = $value;

                return true;
            });

            self::assertTrue($secrets->store(Secrets::AI_API_KEY, null, " sk-or-v1-%2F<b>&amp; \r\n"));
            self::assertTrue($secrets->store(Secrets::IMAP_PASSWORD, 'mailbox-4', 'p@ss "word" %41'));

            self::assertSame([
                'adct_parish_intake_openrouter_api_key' => 'sk-or-v1-%2F<b>&amp;',
                'adct_parish_intake_imap_password_mailbox_4' => 'p@ss "word" %41',
            ], $writes);
        }

        /**
         * @return iterable<string, array{string}>
         */
        public static function unstorableValues(): iterable
        {
            yield 'tab inside' => ["sk-one\ttwo"];
            yield 'line break inside' => ["sk-one\ntwo"];
            yield 'null byte' => ["sk-one\0"];
            yield 'delete character' => ["sk-one\x7F"];
            yield 'only whitespace' => ["  \n "];
        }

        #[DataProvider('unstorableValues')]
        public function testStoreRejectsControlCharactersAndEmptyValuesWithoutWriting(string $value): void
        {
            $written = false;
            $secrets = new Secrets(null, null, static function () use (&$written): bool {
                $written = true;

                return true;
            });

            try {
                $secrets->store(Secrets::OCR_API_KEY, null, $value);
                self::fail('The value was accepted.');
            } catch (InvalidArgumentException) {
                self::assertFalse($written);
            }
        }

        public function testTheDefaultWriterStoresWithoutAutoloadEvenWhenTheValueIsUnchanged(): void
        {
            SecretsOptionsFixture::$options['adct_parish_intake_ocr_api_key'] = 'K811-same';
            SecretsOptionsFixture::$autoload['adct_parish_intake_ocr_api_key'] = true;
            $secrets = new Secrets();

            self::assertTrue($secrets->store(Secrets::AI_API_KEY, null, 'sk-new'));
            self::assertTrue($secrets->store(Secrets::OCR_API_KEY, null, 'K811-same'));

            self::assertSame('sk-new', SecretsOptionsFixture::$options['adct_parish_intake_openrouter_api_key']);
            self::assertFalse(SecretsOptionsFixture::$autoload['adct_parish_intake_openrouter_api_key']);
            self::assertFalse(SecretsOptionsFixture::$autoload['adct_parish_intake_ocr_api_key']);
        }

        /** Fix: keys saved before this change stayed autoloaded until re-typed. */
        public function testKeysSavedWithAutoloadAreSwitchedOffOnceOnUpgrade(): void
        {
            SecretsOptionsFixture::$options['adct_parish_intake_openrouter_api_key'] = 'sk-old';
            SecretsOptionsFixture::$autoload['adct_parish_intake_openrouter_api_key'] = 'yes';

            Secrets::stopAutoloadingStoredSecrets();

            self::assertSame([
                'adct_parish_intake_openrouter_api_key' => false,
                'adct_parish_intake_imap_password' => false,
                'adct_parish_intake_ocr_api_key' => false,
                Secrets::AUTOLOAD_UPGRADE_OPTION => null,
            ], SecretsOptionsFixture::$autoload);
            self::assertSame('sk-old', SecretsOptionsFixture::$options['adct_parish_intake_openrouter_api_key']);
            self::assertSame('1', SecretsOptionsFixture::$options[Secrets::AUTOLOAD_UPGRADE_OPTION]);

            SecretsOptionsFixture::$autoload['adct_parish_intake_ocr_api_key'] = 'yes';
            Secrets::stopAutoloadingStoredSecrets();

            self::assertSame('yes', SecretsOptionsFixture::$autoload['adct_parish_intake_ocr_api_key'], 'The upgrade runs only once.');
        }

        /**
         * @param array<string, mixed> $constants
         * @param array<string, mixed> $options
         */
        private function secrets(array $constants, array $options): Secrets
        {
            return new Secrets(
                static fn (string $name): mixed => $constants[$name] ?? null,
                static fn (string $name): mixed => $options[$name] ?? null
            );
        }
    }
}
