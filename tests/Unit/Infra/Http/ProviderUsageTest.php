<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http {
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        /** Keeps the swallowed-failure log line out of the test output. */
        function error_log(string $message): bool
        {
            $GLOBALS['adct_provider_usage_log'][] = $message;

            return true;
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Http {
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use ADCT\ParishIntake\Infra\Http\CallGate;
    use ADCT\ParishIntake\Infra\Http\ProviderUsage;
    use DateTimeImmutable;
    use DateTimeZone;
    use InvalidArgumentException;
    use PHPUnit\Framework\TestCase;

    /** ADR 0032: AI and OCR usage counted per UTC day, service, provider and model. */
    final class ProviderUsageTest extends TestCase
    {
        private UsageDatabase $database;

        protected function setUp(): void
        {
            $this->database = new UsageDatabase();
            $GLOBALS['adct_provider_usage_log'] = [];
        }

        public function testEachOutcomeIsOneUpsertOnItsUtcDayRowAndOldRowsArePruned(): void
        {
            // 01:30 in Johannesburg is still the previous UTC day, the day the daily cap counts.
            $this->usage('2026-12-14 01:30:00')->record(CallGate::AI, 'openrouter', 'qwen/model:free', ProviderUsage::TIMEOUTS);

            self::assertCount(2, $this->database->queries);
            self::assertSame(
                "INSERT INTO `wp_adct_pi_provider_usage` (usage_date, service, provider, model, timeouts, updated_at) VALUES ('2026-12-13', 'ai', 'openrouter', 'qwen/model:free', 1, '2026-12-13 23:30:00')"
                . ' ON DUPLICATE KEY UPDATE timeouts = timeouts + 1, updated_at = VALUES(updated_at)',
                $this->database->queries[0]
            );
            self::assertSame("DELETE FROM `wp_adct_pi_provider_usage` WHERE usage_date < '2026-09-04'", $this->database->queries[1]);
        }

        public function testLongLabelsAreCutToTheirColumns(): void
        {
            $this->usage()->record(CallGate::OCR, str_repeat('p', 80), str_repeat('m', 150), ProviderUsage::CALLS);

            self::assertStringContainsString("'" . str_repeat('p', 50) . "', '" . str_repeat('m', 100) . "'", $this->database->queries[0]);
        }

        public function testADatabaseFailureNeverReachesTheProviderCall(): void
        {
            $this->database->fail = true;

            $this->usage()->record(CallGate::AI, 'groq', 'model', ProviderUsage::CALLS);

            self::assertCount(1, $GLOBALS['adct_provider_usage_log']);
            self::assertStringContainsString('Provider usage was not recorded', $GLOBALS['adct_provider_usage_log'][0]);
        }

        public function testAnUnknownCounterOrServiceIsAProgrammingError(): void
        {
            $this->expectException(InvalidArgumentException::class);
            $this->usage()->record(CallGate::AI, 'groq', 'model', 'calls = 0, provider');
        }

        public function testAnUnknownServiceIsRefused(): void
        {
            $this->expectException(InvalidArgumentException::class);
            $this->usage()->record('sms', 'groq', 'model', ProviderUsage::CALLS);
        }

        public function testTheReportCoversTheLastDaysTodayIncludedWithNumbersAsIntegers(): void
        {
            $this->database->rows = [
                ['usage_date' => '2026-12-14', 'service' => 'ai', 'provider' => 'groq', 'model' => 'm1', 'calls' => '3', 'failures' => '1', 'timeouts' => '0', 'rate_limited' => '1', 'cap_hits' => '0', 'cooldown_skips' => '2'],
            ];

            $rows = $this->usage()->report(30);

            self::assertStringContainsString("WHERE usage_date >= '2026-11-15' ORDER BY usage_date DESC", $this->database->selects[0]);
            self::assertSame(3, $rows[0]['calls']);
            self::assertSame(2, $rows[0]['cooldown_skips']);
            self::assertSame('m1', $rows[0]['model']);
        }

        public function testTheReportIsLimitedToTheRetainedDays(): void
        {
            $this->expectException(InvalidArgumentException::class);
            $this->usage()->report(101);
        }

        public function testTotalsSumEachProviderAndModelBusiestFirst(): void
        {
            $row = static fn (string $date, string $service, string $model, int $calls, int $failures): array => [
                'usage_date' => $date, 'service' => $service, 'provider' => 'p', 'model' => $model, 'calls' => $calls,
                'failures' => $failures, 'timeouts' => 0, 'rate_limited' => 0, 'cap_hits' => 1, 'cooldown_skips' => 0,
            ];

            $totals = ProviderUsage::totals([
                $row('2026-12-14', 'ocr', '', 1, 0),
                $row('2026-12-14', 'ai', 'm1', 2, 1),
                $row('2026-12-13', 'ai', 'm1', 4, 0),
            ]);

            self::assertSame(['ai', 'm1', 6, 1, 2], [$totals[0]['service'], $totals[0]['model'], $totals[0]['calls'], $totals[0]['failures'], $totals[0]['cap_hits']]);
            self::assertSame(['ocr', 1], [$totals[1]['service'], $totals[1]['calls']]);
            self::assertArrayNotHasKey('usage_date', $totals[0]);
        }

        private function usage(string $now = '2026-12-14 10:00:00'): ProviderUsage
        {
            $clock = new class (new DateTimeImmutable($now, new DateTimeZone('Africa/Johannesburg'))) implements ClockInterface {
                public function __construct(private DateTimeImmutable $now)
                {
                }

                public function now(): DateTimeImmutable
                {
                    return $this->now;
                }
            };

            return new ProviderUsage($this->database, $clock);
        }
    }

    final class UsageDatabase extends DatabaseConnection
    {
        /** @var list<string> */
        public array $queries = [];

        /** @var list<string> */
        public array $selects = [];

        /** @var list<array<string, mixed>> */
        public array $rows = [];

        public bool $fail = false;

        public function __construct()
        {
        }

        public function prefix(): string
        {
            return 'wp_';
        }

        public function prepare(string $query, mixed ...$arguments): string
        {
            return vsprintf(str_replace('%s', "'%s'", $query), array_map(static fn (mixed $value): string => addslashes((string) $value), $arguments));
        }

        public function query(string $query): int|false
        {
            $this->queries[] = $query;

            return $this->fail ? false : 1;
        }

        public function getResults(string $query): array
        {
            $this->selects[] = $query;

            return $this->rows;
        }

        public function clearLastError(): void
        {
        }

        public function lastError(): string
        {
            return $this->fail ? 'Table does not exist' : '';
        }
    }
}
