<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Infra\Database\DatabaseConnection;

/** Answers reads by the first matching SQL fragment and records every statement with its arguments inlined. */
final class ReplyDatabase extends DatabaseConnection
{
    /** @var array<string, array<string, mixed>|null> */
    public array $rows = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $results = [];

    /** @var list<string> */
    public array $writes = [];

    /** @var list<string> */
    public array $reads = [];

    public function __construct()
    {
    }

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return (string) preg_replace_callback('/%[sd]/', static function (array $match) use (&$arguments): string {
            $value = array_shift($arguments);

            return $match[0] === '%d' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
        }, $query);
    }

    public function getRow(string $query): ?array
    {
        $this->reads[] = $query;
        foreach ($this->rows as $fragment => $row) {
            if (str_contains($query, $fragment)) {
                return $row;
            }
        }

        return null;
    }

    public function getResults(string $query): array
    {
        $this->reads[] = $query;
        foreach ($this->results as $fragment => $rows) {
            if (str_contains($query, $fragment)) {
                return $rows;
            }
        }

        return [];
    }

    public function query(string $query): int|false
    {
        $this->writes[] = $query;

        return 1;
    }

    public function write(string $prefix): string
    {
        return $this->writesLike($prefix)[0] ?? throw new \RuntimeException('No ' . $prefix . ' was written.');
    }

    /** @return list<string> */
    public function writesLike(string $prefix): array
    {
        return array_values(array_filter($this->writes, static fn (string $sql): bool => str_starts_with($sql, $prefix)));
    }

    public function read(string $fragment): string
    {
        foreach ($this->reads as $sql) {
            if (str_contains($sql, $fragment)) {
                return $sql;
            }
        }
        throw new \RuntimeException('No read of ' . $fragment);
    }

    public function escapeLike(string $text): string
    {
        return $text;
    }

    public function insertId(): int
    {
        return 0;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return '';
    }
}
