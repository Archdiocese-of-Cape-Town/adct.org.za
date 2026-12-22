<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Support;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRecord;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStore;
use DateTimeImmutable;

/** The token store of a fake database that also keeps the tokens, so one transaction rolls both back. */
final class DelegatingTokenStore extends ActionTokenStore
{
    public function __construct(private readonly object $database)
    {
    }

    public function create(ActionTokenRecord $record): void
    {
        $this->database->create($record);
    }

    public function findByHash(string $tokenHash): ?ActionTokenRecord
    {
        return $this->database->findByHash($tokenHash);
    }

    public function consume(string $tokenHash, ActionTokenBinding $binding, DateTimeImmutable $now): bool
    {
        return $this->database->consume($tokenHash, $binding, $now);
    }
}
