<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

/** Appends one audit row; there is deliberately no update or delete (only the retention job removes rows). */
interface AuditWriter
{
    /**
     * @param string               $actor       An email address, or ActorResolver::SYSTEM_ACTOR for unattended jobs.
     * @param string               $subjectType One of the AuditSubjectType constants.
     * @param int                  $subjectId   0 when the action is not about one row.
     * @param array<string, mixed> $details     The diff or note. Must not contain secrets.
     *
     * @throws \RuntimeException if the row was not written.
     */
    public function write(
        string $actor,
        AuditAction $action,
        string $subjectType,
        int $subjectId,
        array $details
    ): int;
}
