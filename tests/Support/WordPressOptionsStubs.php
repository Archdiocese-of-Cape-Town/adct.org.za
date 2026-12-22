<?php

declare(strict_types=1);

/**
 * The single option-store stub every test that touches a namespaced WordPress option function must
 * require. PHP fatals on a second declaration of the same namespaced function, so the option stubs for
 * `ADCT\ParishIntake\Ops`, `ADCT\ParishIntake\Infra\Jobs` and `ADCT\ParishIntake\Intake\Ocr` and `ADCT\ParishIntake\Infra\Http` live here, once, and all of them
 * read and write the one `$GLOBALS['wpdb']` fake that `new_options_database()` seeds in setUp().
 *
 * The fake doubles as the `DatabaseConnection` the job lock writes through, modelling only the
 * options-table statements the lock issues (INSERT IGNORE, compare-and-swap UPDATE and DELETE, SELECT).
 */

namespace {
    final class FakeWordPressOptionsDatabase extends \ADCT\ParishIntake\Infra\Database\DatabaseConnection
    {
        public string $options = 'wp_options';
        public string $prefix = 'wp_';
        public string $last_error = '';

        /** @var array<string, mixed> */
        public array $rows = [];

        /** @var array<string, mixed> */
        public array $autoload = [];

        /** @var list<array{0: string, 1: mixed}> Every update_option() call, in order. */
        public array $writes = [];

        /** Runs before each query(), so a test can interleave a competing writer. */
        public ?\Closure $beforeQuery = null;

        public function prefix(): string
        {
            return $this->prefix;
        }

        public function prepare(string $query, mixed ...$arguments): string
        {
            foreach ($arguments as $argument) {
                $position = strpos($query, '%s');

                if ($position === false) {
                    throw new \RuntimeException('The SQL fixture received too many values.');
                }

                $query = substr_replace($query, "'" . addslashes((string) $argument) . "'", $position, 2);
            }

            return $query;
        }

        public function getRow(string $query): ?array
        {
            if (preg_match("/^SELECT option_value FROM `wp_options` WHERE option_name = '([^']+)'/", $query, $m) !== 1) {
                throw new \RuntimeException('The SQL fixture received an unexpected select.');
            }

            $name = stripslashes($m[1]);

            return array_key_exists($name, $this->rows) ? ['option_value' => $this->rows[$name]] : null;
        }

        public function query(string $query): int|false
        {
            if ($this->beforeQuery !== null) {
                ($this->beforeQuery)($query);
            }

            $value = "'((?:[^'\\\\]|\\\\.)*)'";

            if (preg_match("/^INSERT IGNORE INTO `wp_options` \\(option_name, option_value, autoload\\) VALUES \\($value, $value, 'no'\\)$/", $query, $m) === 1) {
                [$name, $new] = [stripslashes($m[1]), stripslashes($m[2])];

                if (array_key_exists($name, $this->rows)) {
                    return 0;
                }

                $this->rows[$name] = $new;
                $this->autoload[$name] = 'no';

                return 1;
            }

            if (preg_match("/^UPDATE `wp_options` SET option_value = $value WHERE option_name = $value AND option_value = $value$/", $query, $m) === 1) {
                [$new, $name, $old] = [stripslashes($m[1]), stripslashes($m[2]), stripslashes($m[3])];

                if (($this->rows[$name] ?? null) !== $old) {
                    return 0;
                }

                $this->rows[$name] = $new;

                return 1;
            }

            if (preg_match("/^DELETE FROM `wp_options` WHERE option_name = $value AND option_value = $value$/", $query, $m) === 1) {
                [$name, $old] = [stripslashes($m[1]), stripslashes($m[2])];

                if (($this->rows[$name] ?? null) !== $old) {
                    return 0;
                }

                unset($this->rows[$name], $this->autoload[$name]);

                return 1;
            }

            throw new \RuntimeException('The SQL fixture received an unexpected query: ' . $query);
        }

        public function getResults(string $query): array
        {
            throw new \RuntimeException('The options fixture does not model getResults().');
        }

        public function escapeLike(string $text): string
        {
            return addcslashes($text, '_%\\');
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
            $this->last_error = '';
        }

        public function lastError(): string
        {
            return $this->last_error;
        }
    }
}

namespace {
    /**
     * Seed a fresh shared option store for one test.
     *
     * Reusing whatever `$GLOBALS['wpdb']` happens to hold would leak rows
     * between tests, and leaving it unset would make the first option read a
     * fatal, so every consumer calls this from setUp().
     *
     * @param array<string, mixed> $rows
     */
    function new_options_database(array $rows = []): FakeWordPressOptionsDatabase
    {
        $database = new FakeWordPressOptionsDatabase();
        $database->rows = $rows;

        $GLOBALS['wpdb'] = $database;

        return $database;
    }
}

namespace ADCT\ParishIntake\Ops {

    if (! function_exists('ADCT\ParishIntake\Ops\add_option')) {
        function add_option(string $option, $value = '', string $deprecated = '', $autoload = 'yes'): bool
        {
            $database = $GLOBALS['wpdb'] ?? null;

            if ($database === null) {
                $database = new_options_database();
            }

            if (array_key_exists($option, $database->rows)) {
                return false;
            }

            $database->rows[$option] = $value;
            $database->autoload[$option] = $autoload;

            return true;
        }
    }

    if (! function_exists('ADCT\ParishIntake\Ops\get_option')) {
        function get_option(string $option, $default = false)
        {
            $database = $GLOBALS['wpdb'] ?? null;

            return $database === null ? $default : ($database->rows[$option] ?? $default);
        }
    }

    if (! function_exists('ADCT\ParishIntake\Ops\update_option')) {
            /**
             * WordPress returns true when the stored value actually changed, and
             * JobStateStore::save() leans on that to tell a real write
             * from a no-op, so the double has to make the same distinction.
             */
            function update_option(string $option, $value, $autoload = null): bool
            {
                $database = $GLOBALS['wpdb'] ?? null;

                if ($database === null) {
                    $database = new_options_database();
                }

                $changed = ! array_key_exists($option, $database->rows) || $database->rows[$option] !== $value;
                $database->writes[] = [$option, $value];
                $database->rows[$option] = $value;
                $database->autoload[$option] = $autoload;

                return $changed;
            }
        }

        if (! function_exists('ADCT\ParishIntake\Ops\delete_option')) {
            function delete_option(string $option): bool
            {
                $database = $GLOBALS['wpdb'] ?? null;

                if ($database === null) {
                    return false;
                }

                $present = array_key_exists($option, $database->rows);
                unset($database->rows[$option], $database->autoload[$option]);

                return $present;
            }
        }
}

namespace ADCT\ParishIntake\Infra\Jobs {
    if (! function_exists('ADCT\ParishIntake\Infra\Jobs\get_option')) {
        function get_option(string $option, $default = false)
        {
            return \ADCT\ParishIntake\Ops\get_option($option, $default);
        }
    }

    if (! function_exists('ADCT\ParishIntake\Infra\Jobs\update_option')) {
        function update_option(string $option, $value, $autoload = null): bool
        {
            return \ADCT\ParishIntake\Ops\update_option($option, $value, $autoload);
        }
    }
}

namespace ADCT\ParishIntake\Infra\Http {
    if (! function_exists('ADCT\ParishIntake\Infra\Http\get_option')) {
        function get_option(string $option, $default = false)
        {
            return \ADCT\ParishIntake\Ops\get_option($option, $default);
        }
    }

    if (! function_exists('ADCT\ParishIntake\Infra\Http\update_option')) {
        function update_option(string $option, $value, $autoload = null): bool
        {
            return \ADCT\ParishIntake\Ops\update_option($option, $value, $autoload);
        }
    }
}

namespace ADCT\ParishIntake\Intake\Ocr {
    if (! function_exists('ADCT\ParishIntake\Intake\Ocr\get_option')) {
        function get_option(string $option, $default = false)
        {
            return \ADCT\ParishIntake\Ops\get_option($option, $default);
        }
    }
}
