<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail;

use InvalidArgumentException;

/**
 * Outbound test mode: when enabled, only allow-listed addresses or exact @domains receive queue mail.
 *
 * Any invalid stored setting suppresses all queue mail until it is corrected.
 */
final class TestModeSettings
{
    public const TEST_MODE_OPTION = 'adct_pi_test_mode';
    public const ALLOWLIST_OPTION = 'adct_pi_test_allowlist';
    public const MODE_DISABLED = 'disabled';
    public const MODE_ENABLED = 'enabled';

    private const INVALID_ALLOWLIST = 'The test-mode allow-list is invalid. Use one email address or an exact domain prefixed with "@" per line. All Parish Intake outbound queue mail is suppressed until it is corrected.';
    private const INVALID_ENTRY = 'Every mail allowlist entry must be an email address or an exact domain prefixed with "@".';

    /**
     * @param list<string> $allowlist Entries as stored, for redisplay.
     * @param list<string> $emails
     * @param list<string> $domains
     */
    private function __construct(
        private readonly ?string $mode,
        private readonly array $allowlist,
        private readonly array $emails,
        private readonly array $domains,
        private readonly ?string $configurationError
    ) {
    }

    public static function current(): self
    {
        return self::fromValues(
            get_option(self::TEST_MODE_OPTION, self::MODE_DISABLED),
            get_option(self::ALLOWLIST_OPTION, [])
        );
    }

    public static function fromValues(mixed $mode, mixed $allowlist): self
    {
        $display = is_array($allowlist) && array_is_list($allowlist)
            ? array_map(static fn (mixed $entry): string => is_string($entry) ? $entry : '', $allowlist)
            : [];

        if (! is_string($mode) || ! in_array($mode, [self::MODE_DISABLED, self::MODE_ENABLED], true)) {
            return new self(
                null,
                $display,
                [],
                [],
                'The test-mode setting is invalid. All Parish Intake outbound queue mail is suppressed until it is corrected.'
            );
        }

        if (! is_array($allowlist) || ! array_is_list($allowlist)) {
            return new self($mode, [], [], [], self::INVALID_ALLOWLIST);
        }

        try {
            [$emails, $domains] = self::parseAllowlist($allowlist);
        } catch (InvalidArgumentException) {
            return new self($mode, $display, [], [], self::INVALID_ALLOWLIST);
        }

        if ($mode === self::MODE_ENABLED && $allowlist === []) {
            return new self(
                $mode,
                [],
                [],
                [],
                'Test mode is enabled with an empty allow-list. All Parish Intake outbound queue mail is suppressed until at least one email address or exact @domain is added.'
            );
        }

        return new self($mode, $display, $emails, $domains, null);
    }

    /**
     * Splits allow-list entries into normalised addresses and exact domains.
     *
     * @param array<mixed> $allowlist
     *
     * @return array{0: list<string>, 1: list<string>}
     *
     * @throws InvalidArgumentException on any entry that is neither an address nor "@domain".
     */
    private static function parseAllowlist(array $allowlist): array
    {
        $emails = [];
        $domains = [];

        foreach ($allowlist as $entry) {
            if (! is_string($entry)) {
                throw new InvalidArgumentException(self::INVALID_ENTRY);
            }

            $entry = strtolower(trim($entry));

            if (str_starts_with($entry, '@')) {
                $domain = substr($entry, 1);

                if (
                    strlen($domain) > 253
                    || ! str_contains($domain, '.')
                    || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                ) {
                    throw new InvalidArgumentException(self::INVALID_ENTRY);
                }

                $domains[] = $domain;

                continue;
            }

            try {
                $emails[] = (new OutboundEmail($entry, 'Allowlist validation', ' ', '', MailPriority::REMINDER_OR_DIGEST))
                    ->recipient;
            } catch (InvalidArgumentException $failure) {
                throw new InvalidArgumentException(self::INVALID_ENTRY, 0, $failure);
            }
        }

        return [array_values(array_unique($emails)), array_values(array_unique($domains))];
    }

    public function isEnabled(): bool
    {
        return $this->mode === self::MODE_ENABLED;
    }

    public function modeValue(): string
    {
        return $this->mode ?? '';
    }

    /**
     * @return list<string>
     */
    public function allowlistForDisplay(): array
    {
        return $this->allowlist;
    }

    public function configurationError(): ?string
    {
        return $this->configurationError;
    }

    public function allowsRecipient(string $normalizedRecipient): bool
    {
        if ($this->configurationError !== null) {
            return false;
        }

        if (! $this->isEnabled()) {
            return true;
        }

        $recipient = strtolower(trim($normalizedRecipient));

        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        if (in_array($recipient, $this->emails, true)) {
            return true;
        }

        $separator = strrpos($recipient, '@');

        return $separator !== false && in_array(substr($recipient, $separator + 1), $this->domains, true);
    }
}
