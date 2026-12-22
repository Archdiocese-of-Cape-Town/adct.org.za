<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

use DateTimeImmutable;

/** One audit row as the screens see it; details stay the raw stored string, which may not be JSON. */
final class AuditEntry
{
    public function __construct(
        public readonly int $id,
        public readonly string $actor,
        public readonly string $action,
        public readonly string $subjectType,
        public readonly int $subjectId,
        public readonly ?string $details,
        public readonly DateTimeImmutable $createdAt
    ) {
    }

    /** @return array<string, mixed>|null Null when the details are empty or not a JSON object/array. */
    public function decoded(): ?array
    {
        if ($this->details === null || trim($this->details) === '') {
            return null;
        }

        $decoded = json_decode($this->details, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** The action's label, or the stored value for an action this version does not know. */
    public function actionLabel(): string
    {
        return AuditAction::labels()[$this->action] ?? $this->action;
    }

    public function subjectLabel(): string
    {
        return AuditSubjectType::labels()[$this->subjectType] ?? $this->subjectType;
    }

    /** "Event candidate #12", or just the type when the row has no subject id. */
    public function subjectLabelWithId(): string
    {
        return $this->subjectId < 1 ? $this->subjectLabel() : sprintf('%s #%d', $this->subjectLabel(), $this->subjectId);
    }
}
