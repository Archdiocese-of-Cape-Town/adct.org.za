<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Sources;

use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use InvalidArgumentException;

final class Source
{
    public const DEFAULT_POLL_INTERVAL_MINUTES = 1440;
    public const MINIMUM_POLL_INTERVAL_MINUTES = 10;
    public const MAXIMUM_POLL_INTERVAL_MINUTES = 4294967295;

    public readonly int $id;
    public readonly ?int $parishId;
    public readonly string $type;
    public readonly string $identifier;
    public readonly string $role;
    public readonly string $status;
    public readonly ?int $pollIntervalMinutes;
    public readonly ?string $lastCheckedAt;
    public readonly ?string $lastSuccessAt;
    public readonly ?string $lastItemAt;
    public readonly int $consecutiveFailures;
    public readonly ?string $lastError;
    /** ADR 0031: an administrator vouches for this feed, so its changes are put to the publication authority. */
    public readonly bool $trusted;

    public function __construct(
        int $id,
        ?int $parishId,
        string $type,
        string $identifier,
        string $role = SourceRole::MONITORED,
        string $status = SourceStatus::ACTIVE,
        ?int $pollIntervalMinutes = null,
        ?string $lastCheckedAt = null,
        ?string $lastSuccessAt = null,
        ?string $lastItemAt = null,
        int $consecutiveFailures = 0,
        ?string $lastError = null,
        bool $trusted = false
    ) {
        if ($id < 0 || ($parishId !== null && $parishId < 1)) {
            throw new InvalidArgumentException('A source needs a non-negative ID and a positive parish ID when linked.');
        }

        $this->id = $id;
        $this->parishId = $parishId;
        $this->type = SourceType::assertValid($type);
        $this->identifier = SourceType::normalizeIdentifier($type, $identifier);
        $this->role = SourceRole::assertValid($role);
        $this->status = SourceStatus::assertValid($status);

        if (
            $pollIntervalMinutes !== null
            && (
                $pollIntervalMinutes < self::MINIMUM_POLL_INTERVAL_MINUTES
                || $pollIntervalMinutes > self::MAXIMUM_POLL_INTERVAL_MINUTES
            )
        ) {
            throw new InvalidArgumentException(
                'A source poll interval must be at least 10 minutes and fit the database field.'
            );
        }

        $this->pollIntervalMinutes = $type === SourceType::MANUAL
            ? null
            : ($pollIntervalMinutes ?? self::DEFAULT_POLL_INTERVAL_MINUTES);

        if ($consecutiveFailures < 0) {
            throw new InvalidArgumentException('A source failure count cannot be negative.');
        }

        $this->lastCheckedAt = $lastCheckedAt;
        $this->lastSuccessAt = $lastSuccessAt;
        $this->lastItemAt = $lastItemAt;
        $this->consecutiveFailures = $consecutiveFailures;
        $this->lastError = $lastError;
        $this->trusted = $trusted;
    }

    /** Calendar, PDF and web feed (RSS/Atom) URLs are fetched by the source polling job (ADR 0031, 0033). */
    public function isFeed(): bool
    {
        return in_array($this->type, [SourceType::ICS, SourceType::PDF_URL, SourceType::RSS], true);
    }

    /** How a feed signs its candidates and audit rows: `source:<id>`. */
    public function actor(): string
    {
        return 'source:' . $this->id;
    }

    /**
     * ADR 0031: the publication authority sees a trusted, live parish calendar or PDF as a verified contact of
     * that parish, and anything else (a web feed included, ADR 0033) as unknown, which no authority accepts.
     */
    public function asSender(): SenderLookupResult
    {
        $live = in_array($this->status, [SourceStatus::ACTIVE, SourceStatus::UNRELIABLE], true);

        return $this->trusted && $live && $this->parishId !== null && in_array($this->type, [SourceType::ICS, SourceType::PDF_URL], true)
            ? new SenderLookupResult($this->actor(), SenderTrust::VERIFIED, [$this->parishId])
            : new SenderLookupResult($this->actor(), SenderTrust::UNKNOWN, []);
    }
}
