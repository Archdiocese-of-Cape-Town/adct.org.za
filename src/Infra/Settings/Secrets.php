<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Settings;

use Closure;
use InvalidArgumentException;

/**
 * API keys and mailbox passwords: a non-empty wp-config.php constant wins over the stored option.
 * Every mailbox password is tied to the mailbox's host and username, so editing a mailbox cannot
 * send it to another server: a wp-config.php constant (the mailbox's own or the shared
 * ADCT_PI_IMAP_PASSWORD) is only used for an account an administrator approved, and a stored
 * password is saved with the account it was entered for.
 *
 * Values are never exposed through debug output; stored options are written exactly as typed
 * (surrounding whitespace trimmed) and never autoloaded.
 */
final class Secrets
{
    public const AI_API_KEY = 'ai_api_key';
    public const IMAP_PASSWORD = 'imap_password';
    public const OCR_API_KEY = 'ocr_api_key';

    /** Per-mailbox option holding the host+username fingerprint an administrator approved for the shared constant. */
    private const SHARED_APPROVAL_OPTION = 'adct_parish_intake_imap_shared_approval';

    /** The same, for the mailbox's own ADCT_PI_IMAP_PASSWORD_<MAILBOX> constant. */
    private const CONSTANT_APPROVAL_OPTION = 'adct_parish_intake_imap_constant_approval';

    /** Set once keys saved before secrets were non-autoloaded have been switched off autoload. */
    public const AUTOLOAD_UPGRADE_OPTION = 'adct_pi_secrets_autoload_off';

    /** @var array<string, array{constant: string, option: string}> */
    private const DEFINITIONS = [
        self::AI_API_KEY => [
            'constant' => 'ADCT_PI_AI_API_KEY',
            'option' => 'adct_parish_intake_openrouter_api_key',
        ],
        self::IMAP_PASSWORD => [
            'constant' => 'ADCT_PI_IMAP_PASSWORD',
            'option' => 'adct_parish_intake_imap_password',
        ],
        self::OCR_API_KEY => [
            'constant' => 'ADCT_PI_OCR_API_KEY',
            'option' => 'adct_parish_intake_ocr_api_key',
        ],
    ];

    /** @var Closure(string): mixed */
    private Closure $constantReader;

    /** @var Closure(string): mixed */
    private Closure $optionReader;

    /** @var Closure(string, string): bool */
    private Closure $optionWriter;

    /** @var Closure(string): bool */
    private Closure $optionDeleter;

    /**
     * @param (Closure(string): mixed)|null        $constantReader Reads a constant by name; null reads PHP constants.
     * @param (Closure(string): mixed)|null        $optionReader   Reads an option by name; null uses get_option().
     * @param (Closure(string, string): bool)|null $optionWriter   Stores an option; null uses update_option() without autoload.
     * @param (Closure(string): bool)|null         $optionDeleter  Deletes an option; null uses delete_option().
     */
    public function __construct(
        ?Closure $constantReader = null,
        ?Closure $optionReader = null,
        ?Closure $optionWriter = null,
        ?Closure $optionDeleter = null
    ) {
        $this->constantReader = $constantReader
            ?? static fn (string $name): mixed => defined($name) ? constant($name) : null;
        $this->optionReader = $optionReader
            ?? static fn (string $name): mixed => function_exists('get_option') ? get_option($name, '') : null;
        $this->optionWriter = $optionWriter ?? self::writeOption(...);
        $this->optionDeleter = $optionDeleter ?? self::deleteOption(...);
    }

    public static function constantName(string $secretId, ?string $scope = null): string
    {
        if ($scope === null) {
            return self::definition($secretId)['constant'];
        }

        self::assertScoped($secretId);

        return 'ADCT_PI_IMAP_PASSWORD_' . self::mailboxSuffix($scope);
    }

    public static function optionName(string $secretId, ?string $scope = null): string
    {
        $option = self::definition($secretId)['option'];

        if ($scope === null) {
            return $option;
        }

        self::assertScoped($secretId);

        return $option . '_' . strtolower(self::mailboxSuffix($scope));
    }

    /**
     * The value as it will be stored: surrounding whitespace trimmed, nothing else changed.
     *
     * @throws InvalidArgumentException when the value contains a control character.
     */
    public static function clean(string $submitted): string
    {
        $value = trim($submitted, " \t\n\r\x0B");

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('A secret must not contain control characters such as tabs or line breaks.');
        }

        return $value;
    }

    /**
     * The secret's value: the constant when defined, else the stored option, else ''.
     *
     * Not for mailbox passwords, which are bound to an account; use resolveMailboxPassword().
     */
    public function resolve(string $secretId, ?string $scope = null): string
    {
        $constant = $this->configuredConstantName($secretId, $scope);

        return $constant !== null
            ? (string) $this->read($this->constantReader, $constant)
            : ($this->read($this->optionReader, self::optionName($secretId, $scope)) ?? '');
    }

    public function isConstantConfigured(string $secretId, ?string $scope = null): bool
    {
        return $this->configuredConstantName($secretId, $scope) !== null;
    }

    public function configuredConstantName(string $secretId, ?string $scope = null): ?string
    {
        $constant = self::constantName($secretId, $scope);

        return $this->read($this->constantReader, $constant) !== null ? $constant : null;
    }

    /**
     * A mailbox's password for this host and username: its own constant, else the shared constant,
     * each only once an administrator approved the account; else the password stored for this
     * account; else ''.
     */
    public function resolveMailboxPassword(string $scope, string $accountFingerprint): string
    {
        $constant = $this->mailboxConstantName($scope, $accountFingerprint);

        return $constant !== null
            ? (string) $this->read($this->constantReader, $constant)
            : ($this->storedMailboxPassword($scope, $accountFingerprint) ?? '');
    }

    /** The constant resolveMailboxPassword() would use, or null when it uses the stored option. */
    public function mailboxConstantName(string $scope, string $accountFingerprint): ?string
    {
        $own = $this->configuredConstantName(self::IMAP_PASSWORD, $scope);

        if ($own !== null && $this->isMailboxConstantApproved($scope, $accountFingerprint)) {
            return $own;
        }

        return $this->isSharedMailboxPasswordDefined()
            && $this->isSharedMailboxPasswordApproved($scope, $accountFingerprint)
                ? self::constantName(self::IMAP_PASSWORD)
                : null;
    }

    public function isMailboxConstantApproved(string $scope, string $accountFingerprint): bool
    {
        return $this->matchesApproval(self::approvalOption(self::CONSTANT_APPROVAL_OPTION, $scope), $accountFingerprint);
    }

    /** Records that an administrator allows the mailbox's own constant for this host and username. */
    public function approveMailboxConstant(string $scope, string $accountFingerprint): bool
    {
        self::assertFingerprint($accountFingerprint);

        return ($this->optionWriter)(self::approvalOption(self::CONSTANT_APPROVAL_OPTION, $scope), $accountFingerprint);
    }

    public function revokeMailboxConstant(string $scope): bool
    {
        return ($this->optionDeleter)(self::approvalOption(self::CONSTANT_APPROVAL_OPTION, $scope));
    }

    /** Stores a mailbox password together with the account it was entered for, in one option. */
    public function storeMailboxPassword(string $scope, string $accountFingerprint, string $submitted): bool
    {
        self::assertFingerprint($accountFingerprint);
        $value = self::clean($submitted);

        if ($value === '') {
            throw new InvalidArgumentException('An empty secret cannot be stored.');
        }

        return ($this->optionWriter)(self::optionName(self::IMAP_PASSWORD, $scope), $accountFingerprint . ':' . $value);
    }

    /** Whether a stored password exists and was entered for this host and username. */
    public function hasStoredMailboxPassword(string $scope, string $accountFingerprint): bool
    {
        return $this->storedMailboxPassword($scope, $accountFingerprint) !== null;
    }

    public function isSharedMailboxPasswordDefined(): bool
    {
        return $this->configuredConstantName(self::IMAP_PASSWORD) !== null;
    }

    public function isSharedMailboxPasswordApproved(string $scope, string $accountFingerprint): bool
    {
        return $this->matchesApproval(self::approvalOption(self::SHARED_APPROVAL_OPTION, $scope), $accountFingerprint);
    }

    /** Records that an administrator allows the shared constant for this host and username. */
    public function approveSharedMailboxPassword(string $scope, string $accountFingerprint): bool
    {
        self::assertFingerprint($accountFingerprint);

        return ($this->optionWriter)(self::approvalOption(self::SHARED_APPROVAL_OPTION, $scope), $accountFingerprint);
    }

    public function revokeSharedMailboxPassword(string $scope): bool
    {
        return ($this->optionDeleter)(self::approvalOption(self::SHARED_APPROVAL_OPTION, $scope));
    }

    /** Deletes a mailbox's stored password. */
    public function forgetMailboxPassword(string $scope): bool
    {
        return ($this->optionDeleter)(self::optionName(self::IMAP_PASSWORD, $scope));
    }

    public function hasStoredOption(string $secretId, ?string $scope = null): bool
    {
        return $this->read($this->optionReader, self::optionName($secretId, $scope)) !== null;
    }

    /**
     * Stores a submitted secret exactly as typed (trimmed), never autoloaded.
     *
     * @throws InvalidArgumentException when the value is empty or contains a control character.
     *
     * @return bool Whether the stored option now holds the value.
     */
    public function store(string $secretId, ?string $scope, string $submitted): bool
    {
        $value = self::clean($submitted);

        if ($value === '') {
            throw new InvalidArgumentException('An empty secret cannot be stored.');
        }

        return ($this->optionWriter)(self::optionName($secretId, $scope), $value);
    }

    /**
     * One-time upgrade: AI/OCR keys used to be saved with the default autoload; stop loading them on every request.
     *
     * Mailbox passwords were always saved non-autoloaded, so only the fixed option names need it.
     */
    public static function stopAutoloadingStoredSecrets(): void
    {
        if (get_option(self::AUTOLOAD_UPGRADE_OPTION) === '1') {
            return;
        }

        $options = array_column(self::DEFINITIONS, 'option');

        if (function_exists('wp_set_option_autoload_values')) {
            wp_set_option_autoload_values(array_fill_keys($options, false));
        } else {
            // WordPress before 6.4 has no autoload setter.
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN (%s, %s, %s)",
                ...$options
            ));
            wp_cache_delete('alloptions', 'options');
        }

        update_option(self::AUTOLOAD_UPGRADE_OPTION, '1');
    }

    /** @return array<string, never> */
    public function __debugInfo(): array
    {
        return [];
    }

    private static function writeOption(string $option, string $value): bool
    {
        $updated = update_option($option, $value, false);

        // update_option() leaves autoload alone when the value is unchanged.
        if (function_exists('wp_set_option_autoload')) {
            wp_set_option_autoload($option, false);
        }

        return $updated || get_option($option, false) === $value;
    }

    /** @return bool Whether the option is now absent. */
    private static function deleteOption(string $option): bool
    {
        delete_option($option);

        return get_option($option, false) === false;
    }

    private static function approvalOption(string $prefix, string $scope): string
    {
        return $prefix . '_' . strtolower(self::mailboxSuffix($scope));
    }

    private function matchesApproval(string $option, string $accountFingerprint): bool
    {
        $approved = $this->read($this->optionReader, $option);

        return $approved !== null && $accountFingerprint !== '' && hash_equals($approved, $accountFingerprint);
    }

    /** The stored password when it was saved for this account (stored as "<fingerprint>:<password>"). */
    private function storedMailboxPassword(string $scope, string $accountFingerprint): ?string
    {
        $stored = $this->read($this->optionReader, self::optionName(self::IMAP_PASSWORD, $scope));

        if (
            $stored === null
            || $accountFingerprint === ''
            || preg_match('/\A([a-f0-9]{64}):(.+)\z/s', $stored, $parts) !== 1
            || ! hash_equals($parts[1], $accountFingerprint)
        ) {
            return null;
        }

        return $parts[2];
    }

    private static function assertFingerprint(string $accountFingerprint): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $accountFingerprint) !== 1) {
            throw new InvalidArgumentException('A mailbox account fingerprint must be a SHA-256 value.');
        }
    }

    private function read(Closure $reader, string $name): ?string
    {
        $value = $reader($name);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array{constant: string, option: string}
     */
    private static function definition(string $secretId): array
    {
        if (! isset(self::DEFINITIONS[$secretId])) {
            throw new InvalidArgumentException('Unknown secret identifier: ' . $secretId);
        }

        return self::DEFINITIONS[$secretId];
    }

    private static function assertScoped(string $secretId): void
    {
        self::definition($secretId);

        if ($secretId !== self::IMAP_PASSWORD) {
            throw new InvalidArgumentException('Only mailbox passwords support a scoped secret name.');
        }
    }

    private static function mailboxSuffix(string $mailboxSlug): string
    {
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/i', $mailboxSlug) !== 1) {
            throw new InvalidArgumentException('Mailbox slugs must use letters and numbers separated by single hyphens.');
        }

        return strtoupper(str_replace('-', '_', $mailboxSlug));
    }
}
