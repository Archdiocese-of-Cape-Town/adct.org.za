<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Database;

use InvalidArgumentException;
use RuntimeException;

/** Find, insert, update and delete by id for one table, writing only the columns in FIELD_FORMATS. */
abstract class AbstractRepository
{
    protected const TABLE_SUFFIX = '';

    /** @var array<string, string> Database column to prepared-statement format. */
    protected const FIELD_FORMATS = [];

    public function __construct(protected DatabaseConnection $database)
    {
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $this->assertValidId($id);
        $table = $this->tableName();

        return $this->fetchRow($this->database->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id));
    }

    /** @param array<string, scalar|null> $values */
    public function insert(array $values): int
    {
        if ($values === []) {
            throw new InvalidArgumentException('At least one column is required for an insert.');
        }

        [$columns, $placeholders, $arguments] = $this->prepareColumns($values);
        $table = $this->tableName();
        $query = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', $placeholders));
        $this->execute($this->prepare($query, $arguments), 'insert');
        $id = $this->database->insertId();

        return $id >= 1 ? $id : throw new RuntimeException('The database insert did not return a row ID.');
    }

    /** @param array<string, scalar|null> $values */
    public function update(int $id, array $values): int
    {
        $this->assertValidId($id);

        if ($values === []) {
            throw new InvalidArgumentException('At least one column is required for an update.');
        }

        [, $assignments, $arguments] = $this->prepareColumns($values, true);
        $arguments[] = $id;
        $table = $this->tableName();
        $query = sprintf('UPDATE %s SET %s WHERE id = %%d', $table, implode(', ', $assignments));

        return $this->execute($this->prepare($query, $arguments), 'update');
    }

    public function delete(int $id): int
    {
        $this->assertValidId($id);
        $table = $this->tableName();

        return $this->execute($this->database->prepare("DELETE FROM {$table} WHERE id = %d", $id), 'delete');
    }

    protected function tableName(): string
    {
        return $this->database->prefix() . static::TABLE_SUFFIX;
    }

    /** @return array<int, array<string, mixed>> */
    protected function fetchRows(string $query): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The database read failed: ' . $this->database->lastError());
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    protected function fetchRow(string $query): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The database read failed: ' . $this->database->lastError());
        }

        return $row;
    }

    private function assertValidId(int $id): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('A database row ID must be positive.');
        }
    }

    /**
     * @param array<string, scalar|null> $values
     * @return array{0: string[], 1: string[], 2: array<int, scalar>}
     */
    private function prepareColumns(array $values, bool $asAssignments = false): array
    {
        $columns = [];
        $placeholders = [];
        $arguments = [];

        foreach ($values as $column => $value) {
            if (! is_string($column) || ! isset(static::FIELD_FORMATS[$column])) {
                throw new InvalidArgumentException('The requested database column is not writable.');
            }

            if ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('Database values must be scalar or null.');
            }

            $format = static::FIELD_FORMATS[$column];
            $this->validateValue($format, $value);

            $placeholder = $value === null ? 'NULL' : $format;
            if ($value !== null) {
                $arguments[] = $value;
            }
            $columns[] = '`' . $column . '`';
            $placeholders[] = $asAssignments ? '`' . $column . '` = ' . $placeholder : $placeholder;
        }

        return [$columns, $placeholders, $arguments];
    }

    private function execute(string $query, string $operation): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($query);

        return $result !== false ? $result : throw new RuntimeException('The database ' . $operation . ' failed: ' . $this->database->lastError());
    }

    /** @param array<int, scalar> $arguments */
    private function prepare(string $query, array $arguments): string
    {
        return $arguments === [] ? $query : $this->database->prepare($query, ...$arguments);
    }

    private function validateValue(string $format, mixed $value): void
    {
        if ($value === null || $format === '%s') {
            return;
        }

        if (
            $format === '%d'
            && ! is_int($value)
            && ! is_bool($value)
            && (! is_string($value) || preg_match('/^-?\d+$/D', $value) !== 1)
        ) {
            throw new InvalidArgumentException('An integer database column requires an integer value.');
        }

        if ($format === '%f' && ! is_numeric($value)) {
            throw new InvalidArgumentException('A decimal database column requires a numeric value.');
        }
    }
}
