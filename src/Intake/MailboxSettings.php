<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use InvalidArgumentException;

final readonly class MailboxSettings
{
    public const DEFAULT_PORT = 993;
    public const DEFAULT_MAX_MESSAGE_SIZE_BYTES = 30 * 1024 * 1024;
    /** For a mailbox set up here, so a parish's email is read soon; a monitored source keeps Source's daily default. */
    public const NEW_MAILBOX_POLL_INTERVAL_MINUTES = 10;

    public int $pollIntervalMinutes;

    public function __construct(
        public string $label,
        public string $host,
        public int $port,
        public MailboxEncryption $encryption,
        public string $username,
        public string $inboxFolder,
        public string $processedFolder,
        public int $maxMessageSizeBytes,
        public bool $active,
        public int $id = 0,
        public int $sourceId = 0,
        ?int $pollIntervalMinutes = null,
        public ?string $lastCheckedAt = null,
        public int $consecutiveFailures = 0
    ) {
        if ($id < 0 || $sourceId < 0) {
            throw new InvalidArgumentException('Mailbox and source IDs cannot be negative.');
        }

        $pollIntervalMinutes ??= Source::DEFAULT_POLL_INTERVAL_MINUTES;

        if (
            $pollIntervalMinutes < Source::MINIMUM_POLL_INTERVAL_MINUTES
            || $pollIntervalMinutes > Source::MAXIMUM_POLL_INTERVAL_MINUTES
        ) {
            throw new InvalidArgumentException('The source poll interval is outside the supported range.');
        }

        if ($consecutiveFailures < 0) {
            throw new InvalidArgumentException('The source failure count cannot be negative.');
        }

        $this->pollIntervalMinutes = $pollIntervalMinutes;
    }

    public function withIdentity(int $id, int $sourceId): self
    {
        return new self(
            $this->label,
            $this->host,
            $this->port,
            $this->encryption,
            $this->username,
            $this->inboxFolder,
            $this->processedFolder,
            $this->maxMessageSizeBytes,
            $this->active,
            $id,
            $sourceId,
            $this->pollIntervalMinutes,
            $this->lastCheckedAt,
            $this->consecutiveFailures
        );
    }

    public function withSourcePollingState(
        ?int $pollIntervalMinutes,
        ?string $lastCheckedAt,
        int $consecutiveFailures
    ): self {
        return new self(
            $this->label,
            $this->host,
            $this->port,
            $this->encryption,
            $this->username,
            $this->inboxFolder,
            $this->processedFolder,
            $this->maxMessageSizeBytes,
            $this->active,
            $this->id,
            $this->sourceId,
            $pollIntervalMinutes,
            $lastCheckedAt,
            $consecutiveFailures
        );
    }

    public function secretScope(): string
    {
        if ($this->id < 1) {
            throw new InvalidArgumentException('A saved mailbox ID is required for its password scope.');
        }

        return 'mailbox-' . $this->id;
    }

    /** Where a password is sent: the host (case and trailing dot ignored) and the username. */
    public function accountFingerprint(): string
    {
        return hash('sha256', strtolower(rtrim(trim($this->host), '.')) . "\0" . $this->username);
    }

    public function processedFolderIdentity(): string
    {
        return hash('sha256', implode("\0", [
            strtolower(rtrim($this->host, '.')),
            (string) $this->port,
            $this->encryption->value,
            $this->username,
            $this->processedFolder,
        ]));
    }
}
