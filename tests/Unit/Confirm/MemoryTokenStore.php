<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use DateTimeImmutable;

final class MemoryTokenStore extends ActionTokenStore
{
    public function __construct()
    {
    }

    /** @var array<string, ActionTokenRecord> */
    public array $records = [];

    public function create(ActionTokenRecord $record): void
    {
        $this->records[$record->tokenHash] = $record;
    }

    public function findByHash(string $tokenHash): ?ActionTokenRecord
    {
        return $this->records[$tokenHash] ?? null;
    }

    public function consume(string $tokenHash, ActionTokenBinding $binding, DateTimeImmutable $now): bool
    {
        $record = $this->records[$tokenHash] ?? null;
        if ($record === null || ! $record->binding->equals($binding) || $record->usedAt !== null) {
            return false;
        }
        $this->records[$tokenHash] = new ActionTokenRecord($tokenHash, $record->binding, $record->expiresAt, $now, $record->createdAt);

        return true;
    }

    /** @var list<array{list<string>, string, list<int>}> */
    public array $revoked = [];

    public function revoke(array $purposes, string $subjectType, array $subjectIds, DateTimeImmutable $now): int
    {
        $this->revoked[] = [array_map(static fn ($purpose): string => $purpose->value, $purposes), $subjectType, $subjectIds];

        return 0;
    }

    /** @return list<string> purpose|subject type|subject id|email */
    public function bindings(): array
    {
        return array_values(array_map(
            static fn (ActionTokenRecord $r): string => $r->binding->purpose->value . '|' . $r->binding->subjectType
                . '|' . $r->binding->subjectId . '|' . $r->binding->email,
            $this->records
        ));
    }
}
