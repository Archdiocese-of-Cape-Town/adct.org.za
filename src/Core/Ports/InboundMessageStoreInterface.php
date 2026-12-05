<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ports;

use ADCT\ParishIntake\Core\Ingestion\InboundMessageRecord;
use ADCT\ParishIntake\Core\Ingestion\InboundMessageStoreResult;

interface InboundMessageStoreInterface
{
    /** A stored message with the same content hash, or the same external ID when the hash is null. */
    public function findDuplicate(int $sourceId, string $externalId, ?string $contentHash): ?int;

    public function hasExternalId(int $sourceId, string $externalId): bool;

    public function store(InboundMessageRecord $message, string $timestamp): InboundMessageStoreResult;
}
