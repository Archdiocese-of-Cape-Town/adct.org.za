<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

interface PublicationStoreInterface
{
    /**
     * Lock the candidate, run $prepare under the lock, then persist event, history, occurrences and
     * candidate states in one transaction.
     *
     * @param callable(array<string, mixed>): Publication $prepare
     */
    public function publish(int $candidateId, callable $prepare): int;
}
