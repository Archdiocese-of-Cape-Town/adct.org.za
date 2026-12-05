<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

/** The audit trail read back for the admin screens; write-free so it cannot edit the evidence. */
interface AuditLogReader
{
    /**
     * One page of entries, newest first.
     *
     * @return list<AuditEntry>
     */
    public function entries(AuditQuery $query): array;

    /** Matching entries, capped at AuditLogRepository::MAXIMUM_OFFSET so the COUNT stays bounded. */
    public function count(AuditQuery $query): int;
}
