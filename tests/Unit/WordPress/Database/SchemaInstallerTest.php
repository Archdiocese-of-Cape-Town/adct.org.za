<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\WordPress\Database {
    function get_option(string $option, mixed $default = false): mixed
    {
        return $GLOBALS['adct_schema_options'][$option] ?? $default;
    }

    function update_option(string $option, mixed $value, mixed $autoload = null): bool
    {
        $GLOBALS['adct_schema_options'][$option] = $value;

        return true;
    }

    function delete_option(string $option): bool
    {
        unset($GLOBALS['adct_schema_options'][$option]);

        return true;
    }

    function error_log(string $message): bool
    {
        $GLOBALS['adct_schema_log'][] = $message;

        return true;
    }
}

namespace {
    if (! function_exists('dbDelta')) {
        function dbDelta(string $sql): array
        {
            $GLOBALS['adct_schema_sql'][] = $sql;

            if (isset($GLOBALS['adct_schema_fail_on']) && str_contains($sql, $GLOBALS['adct_schema_fail_on'])) {
                $GLOBALS['adct_schema_db_error'] = 'Table creation refused';
            }

            return [];
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\WordPress\Database {
    use ADCT\ParishIntake\Core\Database\SchemaDefinitions;
    use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
    use ADCT\ParishIntake\WordPress\Database\SchemaInstaller;
    use PHPUnit\Framework\TestCase;

    final class SchemaInstallerTest extends TestCase
    {
        protected function setUp(): void
        {
            $GLOBALS['adct_schema_options'] = [];
            $GLOBALS['adct_schema_sql'] = [];
            $GLOBALS['adct_schema_log'] = [];
            $GLOBALS['adct_schema_db_error'] = '';
            unset($GLOBALS['adct_schema_fail_on']);
        }

        public function testFreshInstallCreatesEveryTableAndRecordsTheVersion(): void
        {
            self::assertTrue($this->installer()->run());

            self::assertCount(count(SchemaDefinitions::statements()), $GLOBALS['adct_schema_sql']);
            self::assertStringStartsWith('CREATE TABLE wp_adct_pi_deaneries (', $GLOBALS['adct_schema_sql'][0]);
            self::assertStringEndsWith(') DEFAULT CHARSET=utf8mb4;', $GLOBALS['adct_schema_sql'][0]);
            self::assertSame(SchemaDefinitions::VERSION, $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION]);
        }

        public function testCurrentVersionIsANoOp(): void
        {
            $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION] = (string) SchemaDefinitions::VERSION;

            self::assertTrue($this->installer()->run());
            self::assertSame([], $GLOBALS['adct_schema_sql']);
        }

        public function testTheLastRetiredChainVersionIsReappliedAndRestamped(): void
        {
            $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION] = 11;
            $GLOBALS['adct_schema_options'][SchemaInstaller::ERROR_OPTION] = 'stale';

            self::assertTrue($this->installer()->run());
            self::assertNotSame([], $GLOBALS['adct_schema_sql']);
            self::assertSame(SchemaDefinitions::VERSION, $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION]);
            self::assertArrayNotHasKey(SchemaInstaller::ERROR_OPTION, $GLOBALS['adct_schema_options']);
        }

        public function testAnOlderPreReleaseDatabaseIsReportedAndNeverTouched(): void
        {
            $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION] = 7;

            self::assertFalse($this->installer()->run());
            self::assertSame([], $GLOBALS['adct_schema_sql']);
            self::assertSame(7, $GLOBALS['adct_schema_options'][SchemaInstaller::VERSION_OPTION]);
            self::assertStringContainsString(
                'schema version 7',
                $GLOBALS['adct_schema_options'][SchemaInstaller::ERROR_OPTION]
            );
        }

        public function testADbDeltaErrorLeavesTheVersionUnrecordedAndRaisesANotice(): void
        {
            $GLOBALS['adct_schema_fail_on'] = 'adct_pi_mail_queue';

            self::assertFalse($this->installer()->run());
            self::assertArrayNotHasKey(SchemaInstaller::VERSION_OPTION, $GLOBALS['adct_schema_options']);
            self::assertArrayHasKey(SchemaInstaller::ERROR_OPTION, $GLOBALS['adct_schema_options']);
            self::assertStringContainsString('Table creation refused', $GLOBALS['adct_schema_log'][0]);
        }

        private function installer(): SchemaInstaller
        {
            return new SchemaInstaller(new class implements DatabaseConnectionInterface {
                public function prefix(): string
                {
                    return 'wp_';
                }

                public function prepare(string $query, mixed ...$arguments): string
                {
                    return $query;
                }

                public function query(string $query): int|false
                {
                    return 0;
                }

                public function getRow(string $query): ?array
                {
                    return null;
                }

                public function getResults(string $query): array
                {
                    return [];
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
                    return 'DEFAULT CHARSET=utf8mb4';
                }

                public function clearLastError(): void
                {
                    $GLOBALS['adct_schema_db_error'] = '';
                }

                public function lastError(): string
                {
                    return $GLOBALS['adct_schema_db_error'];
                }
            });
        }
    }
}
