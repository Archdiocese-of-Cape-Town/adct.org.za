<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

use DateTimeImmutable;
use InvalidArgumentException;

/** A bounded, validated audit read: a required start, a window no longer than retention, a capped page size. */
final class AuditQuery
{
    /** The longest window the screens may ask for, matching audit retention. */
    public const MAXIMUM_WINDOW_MONTHS = 24;

    /** A hard ceiling on rows read for one screen, whatever the filters. */
    public const MAXIMUM_LIMIT = 200;

    public function __construct(
        public readonly string $action = '',
        public readonly string $subjectType = '',
        public readonly int $subjectId = 0,
        public readonly string $actor = '',
        public readonly ?DateTimeImmutable $since = null,
        public readonly ?DateTimeImmutable $until = null,
        public readonly int $limit = 50,
        public readonly int $offset = 0
    ) {
        $problem = match (true) {
            $action !== '' && ! in_array($action, AuditAction::values(), true) => 'Unknown audit action.',
            $subjectType !== '' && ! in_array($subjectType, AuditSubjectType::values(), true) => 'Unknown audit subject type.',
            $subjectId < 0 => 'The audit subject ID cannot be negative.',
            $since === null => 'An audit query needs a start of the window.',
            $until !== null && $until < $since => 'The audit window ends before it starts.',
            $until !== null && $until > $since->modify('+' . self::MAXIMUM_WINDOW_MONTHS . ' months')
                => 'The audit window is longer than the retention period.',
            $limit < 1 || $limit > self::MAXIMUM_LIMIT => 'The audit page size is out of range.',
            $offset < 0 => 'The audit offset cannot be negative.',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    /** The same filters with different paging, so a count and a page describe the same entries. */
    public function withPaging(int $limit, int $offset): self
    {
        return new self(
            $this->action,
            $this->subjectType,
            $this->subjectId,
            $this->actor,
            $this->since,
            $this->until,
            $limit,
            $offset
        );
    }

    /** The most recent `months` of history, the screens' default window. */
    public static function recent(
        DateTimeImmutable $now,
        int $months = 3,
        int $limit = 50,
        int $offset = 0,
        string $action = '',
        string $subjectType = '',
        int $subjectId = 0,
        string $actor = ''
    ): self {
        return new self($action, $subjectType, $subjectId, $actor, self::windowStart($now, $months), null, $limit, $offset);
    }

    /** `months` back from now, clamped to 1..MAXIMUM_WINDOW_MONTHS rather than refused. */
    public static function windowStart(DateTimeImmutable $now, int $months): DateTimeImmutable
    {
        return $now->modify(sprintf('-%d months', max(1, min(self::MAXIMUM_WINDOW_MONTHS, $months))));
    }
}
