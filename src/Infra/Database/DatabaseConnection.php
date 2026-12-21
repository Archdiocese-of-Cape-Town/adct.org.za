<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Database;

use RuntimeException;

/** The plugin's one door to $wpdb. Not final: unit tests subclass it with in-memory fakes. */
class DatabaseConnection
{
    /** @param object|null $wpdb A wpdb (tests); null resolves the global on first use. */
    public function __construct(private ?object $wpdb = null)
    {
    }

    public function prefix(): string
    {
        return (string) $this->wpdb()->prefix;
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        $prepared = $this->wpdb()->prepare($query, ...$arguments);

        return is_string($prepared) ? $prepared : throw new RuntimeException('The WordPress database query could not be prepared.');
    }

    public function query(string $query): int|false
    {
        $result = $this->wpdb()->query($query);

        return is_int($result) || $result === false ? $result : (int) $result;
    }

    public function getRow(string $query): ?array
    {
        $row = $this->wpdb()->get_row($query, ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function getResults(string $query): array
    {
        $rows = $this->wpdb()->get_results($query, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public function escapeLike(string $text): string
    {
        return $this->wpdb()->esc_like($text);
    }

    /** SQL for the text at a JSON path. SQLite (WordPress Playground) already returns it unquoted and has no JSON_UNQUOTE. */
    public function jsonText(string $column, string $path): string
    {
        $value = "JSON_EXTRACT({$column}, '{$path}')";

        return is_a($this->wpdb ?? $GLOBALS['wpdb'] ?? null, 'WP_SQLite_DB') ? $value : "JSON_UNQUOTE({$value})";
    }

    public function insertId(): int
    {
        return (int) $this->wpdb()->insert_id;
    }

    public function charsetCollate(): string
    {
        return (string) $this->wpdb()->get_charset_collate();
    }

    public function clearLastError(): void
    {
        $this->wpdb()->last_error = '';
    }

    public function lastError(): string
    {
        return (string) $this->wpdb()->last_error;
    }

    private function wpdb(): object
    {
        global $wpdb;
        $this->wpdb ??= is_object($wpdb ?? null) ? $wpdb : null;

        return $this->wpdb ?? throw new RuntimeException('The WordPress database connection is unavailable.');
    }
}
