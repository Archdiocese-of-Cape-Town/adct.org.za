<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;

/** Records audit writes instead of inserting them. */
final class RecordingAudit extends AuditLogRepository
{
    /** @var list<array{string, AuditAction, string, int, array<string, mixed>}> */
    public array $writes = [];

    public function __construct()
    {
    }

    public function write(string $actor, AuditAction $action, string $subjectType, int $subjectId, array $details): int
    {
        $this->writes[] = [$actor, $action, $subjectType, $subjectId, $details];

        return count($this->writes);
    }
}
