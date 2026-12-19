<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeImmutable;
use InvalidArgumentException;

/** Issues, inspects and consumes single-use action tokens; only their SHA-256 hash is stored. */
final class ActionTokenService
{
    private const TOKEN_BYTES = 32;

    public function __construct(
        private ActionTokenStore $store,
        private ClockInterface $clock
    ) {
    }

    public function issue(ActionTokenBinding $binding, ?DateTimeImmutable $expiresAt = null): IssuedActionToken
    {
        $now = $this->clock->now();
        $expiresAt ??= $now->modify('+' . $binding->purpose->defaultLifetimeSeconds() . ' seconds');

        if ($expiresAt <= $now) {
            throw new InvalidArgumentException('An action token must expire in the future.');
        }

        $secret = self::encodeToken(random_bytes(self::TOKEN_BYTES));
        $this->store->create(new ActionTokenRecord(hash('sha256', $secret), $binding, $expiresAt, null, $now));

        return new IssuedActionToken($secret, $expiresAt);
    }

    /** Expiry wins over use, so an old used link is reported as expired and shows nothing. */
    public function inspect(string $secret, ?ActionTokenBinding $expectedBinding = null): ActionTokenInspection
    {
        if (! self::isValidSecret($secret)) {
            return new ActionTokenInspection(ActionTokenStatus::INVALID);
        }

        $record = $this->store->findByHash(hash('sha256', $secret));

        if ($record === null || ($expectedBinding !== null && ! $record->binding->equals($expectedBinding))) {
            return new ActionTokenInspection(ActionTokenStatus::INVALID);
        }

        $status = match (true) {
            $record->expiresAt <= $this->clock->now() => ActionTokenStatus::EXPIRED,
            $record->usedAt !== null => ActionTokenStatus::USED,
            default => ActionTokenStatus::VALID,
        };

        return new ActionTokenInspection($status, $record->binding, $record->expiresAt);
    }

    public function consume(string $secret, ActionTokenBinding $expectedBinding): ActionTokenInspection
    {
        $inspection = $this->inspect($secret, $expectedBinding);

        if ($inspection->status !== ActionTokenStatus::VALID) {
            return $inspection;
        }

        if ($this->store->consume(hash('sha256', $secret), $expectedBinding, $this->clock->now())) {
            return new ActionTokenInspection(ActionTokenStatus::CONSUMED, $expectedBinding, $inspection->expiresAt);
        }

        $afterAttempt = $this->inspect($secret, $expectedBinding);

        return $afterAttempt->status === ActionTokenStatus::VALID
            ? new ActionTokenInspection(ActionTokenStatus::INVALID)
            : $afterAttempt;
    }

    /**
     * Kills outstanding links for these subjects (a changed or expired confirmation, a signed-out account).
     *
     * @param list<ActionTokenPurpose> $purposes
     * @param list<int> $subjectIds
     */
    public function revoke(array $purposes, string $subjectType, array $subjectIds): int
    {
        return $this->store->revoke($purposes, $subjectType, $subjectIds, $this->clock->now());
    }

    private static function encodeToken(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function isValidSecret(string $secret): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $secret) !== 1) {
            return false;
        }

        $decoded = base64_decode(strtr($secret, '-_', '+/') . '=', true);

        return is_string($decoded)
            && strlen($decoded) === self::TOKEN_BYTES
            && hash_equals(self::encodeToken($decoded), $secret);
    }
}
