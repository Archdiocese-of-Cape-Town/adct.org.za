<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * The adct_pi_audit_log table: the reader and the append path.
 *
 * A few older write sites insert rows inline to share a transaction with the change they describe.
 */
final class AuditLogRepository implements AuditLogReader, AuditWriter
{
    /** The largest offset a screen may page to. */
    public const MAXIMUM_OFFSET = 10000;

    private ?string $audit = null;

    public function __construct(
        private readonly DatabaseConnectionInterface $database,
        private readonly ClockInterface $clock
    ) {
    }

    /** Read on first query: the prefix needs a live connection, which install-time construction lacks. */
    private function table(): string
    {
        if ($this->audit !== null) {
            return $this->audit;
        }

        $prefix = $this->database->prefix();

        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new InvalidArgumentException('The database prefix is invalid.');
        }

        return $this->audit = "`{$prefix}adct_pi_audit_log`";
    }

    /**
     * @return list<AuditEntry>
     */
    public function entries(AuditQuery $query): array
    {
        [$where, $arguments] = $this->conditions($query);
        $limit = $query->limit;
        $offset = min($query->offset, self::MAXIMUM_OFFSET);
        $entries = [];

        foreach ($this->rows($this->prepared(
            "SELECT id, actor, action, subject_type, subject_id, details, created_at FROM {$this->table()}"
            . " WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
            [...$arguments, $limit, $offset]
        )) as $row) {
            $createdAt = $this->timestamp($row['created_at'] ?? null);

            if ($createdAt === null) {
                // A row with no readable time cannot be placed in a time-ordered log.
                continue;
            }

            $details = $row['details'] ?? null;

            $entries[] = new AuditEntry(
                (int) ($row['id'] ?? 0),
                (string) ($row['actor'] ?? ''),
                (string) ($row['action'] ?? ''),
                (string) ($row['subject_type'] ?? ''),
                (int) ($row['subject_id'] ?? 0),
                is_string($details) && $details !== '' ? $details : null,
                $createdAt
            );
        }

        return $entries;
    }

    public function count(AuditQuery $query): int
    {
        [$where, $arguments] = $this->conditions($query);
        $rows = $this->rows($this->prepared(
            "SELECT COUNT(*) AS total FROM (SELECT id FROM {$this->table()} WHERE {$where}"
            . ' LIMIT ' . self::MAXIMUM_OFFSET . ') counted',
            $arguments
        ));
        $total = $rows[0]['total'] ?? 0;

        return is_numeric($total) ? (int) $total : 0;
    }

    /**
     * @param array<string, mixed> $details
     */
    public function write(
        string $actor,
        AuditAction $action,
        string $subjectType,
        int $subjectId,
        array $details
    ): int {
        if ($actor === '') {
            throw new InvalidArgumentException('An audit entry needs an actor.');
        }

        if (! in_array($subjectType, AuditSubjectType::values(), true)) {
            throw new InvalidArgumentException('Unknown audit subject type.');
        }

        if ($subjectId < 0) {
            throw new InvalidArgumentException('The audit subject ID cannot be negative.');
        }

        $now = $this->now();
        $inserted = $this->execute($this->database->prepare(
            "INSERT INTO {$this->table()} (actor, action, subject_type, subject_id, details, created_at, updated_at)"
            . ' VALUES (%s, %s, %s, %d, %s, %s, %s)',
            $actor,
            $action->value,
            $subjectType,
            $subjectId,
            $this->encode($details),
            $now,
            $now
        ));

        if ($inserted !== 1) {
            throw new RuntimeException('The audit record could not be saved.');
        }

        return $this->database->insertId();
    }

    /**
     * A bounded window plus indexed filters; the actor filter is an escaped substring match.
     *
     * @return array{0: string, 1: list<string|int>}
     */
    private function conditions(AuditQuery $query): array
    {
        $clauses = ['created_at >= %s'];
        $arguments = [$this->format($query->since->setTimezone(new DateTimeZone('UTC')))];

        if ($query->until !== null) {
            $clauses[] = 'created_at <= %s';
            $arguments[] = $this->format($query->until->setTimezone(new DateTimeZone('UTC')));
        }

        if ($query->action !== '') {
            $clauses[] = 'action = %s';
            $arguments[] = $query->action;
        }

        if ($query->subjectType !== '') {
            $clauses[] = 'subject_type = %s';
            $arguments[] = $query->subjectType;
        }

        if ($query->subjectId > 0) {
            $clauses[] = 'subject_id = %d';
            $arguments[] = $query->subjectId;
        }

        if ($query->actor !== '') {
            $clauses[] = 'actor LIKE %s';
            $arguments[] = '%' . $this->database->escapeLike($query->actor) . '%';
        }

        return [implode(' AND ', $clauses), $arguments];
    }

    private function format(DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $details
     */
    private function encode(array $details): string
    {
        try {
            return json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The audit details could not be encoded.', 0, $failure);
        }
    }

    private function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

        if ($moment === false || $moment->format('Y-m-d H:i:s') !== $value) {
            return null;
        }

        return $moment;
    }

    private function now(): string
    {
        return $this->format($this->clock->now()->setTimezone(new DateTimeZone('UTC')));
    }

    /**
     * @param list<string|int> $arguments
     */
    private function prepared(string $query, array $arguments): string
    {
        return $arguments === [] ? $query : $this->database->prepare($query, ...$arguments);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $query): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The audit log could not be read: ' . $this->database->lastError());
        }

        return $rows;
    }

    private function execute(string $query): int|false
    {
        $this->database->clearLastError();
        $result = $this->database->query($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The audit log could not be written: ' . $this->database->lastError());
        }

        return $result;
    }
}