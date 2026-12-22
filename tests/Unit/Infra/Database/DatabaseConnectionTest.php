<?php

declare(strict_types=1);

namespace {
    if (! class_exists('WP_SQLite_DB')) {
        class WP_SQLite_DB
        {
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Database {

    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use PHPUnit\Framework\TestCase;

    final class DatabaseConnectionTest extends TestCase
    {
        /** #258: SQLite returns the text already unquoted and has no JSON_UNQUOTE. */
        public function testJsonTextIsUnquotedOnlyWhereTheDatabaseReturnsAQuotedValue(): void
        {
            self::assertSame(
                "JSON_UNQUOTE(JSON_EXTRACT(c.fields, '$.title'))",
                (new DatabaseConnection(new \stdClass()))->jsonText('c.fields', '$.title')
            );
            self::assertSame(
                "JSON_EXTRACT(c.fields, '$.title')",
                (new DatabaseConnection(new \WP_SQLite_DB()))->jsonText('c.fields', '$.title')
            );
        }
    }
}
