<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Http;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * AI and OCR usage per UTC day (the daily cap's day), service, provider and model (ADR 0032): one counter
 * row upserted per outcome, kept for 100 days, read by the Health page. Not final: tests subclass it.
 */
class ProviderUsage
{
    public const CALLS = 'calls';
    public const FAILURES = 'failures';
    public const TIMEOUTS = 'timeouts';
    /** The provider answered HTTP 429. */
    public const RATE_LIMITED = 'rate_limited';
    /** Our own daily cap was spent, so no request was made. */
    public const CAP_HITS = 'cap_hits';
    /** Skipped while backing off after a rate limit or an outage. */
    public const COOLDOWN_SKIPS = 'cooldown_skips';
    public const COUNTERS = [self::CALLS, self::FAILURES, self::TIMEOUTS, self::RATE_LIMITED, self::CAP_HITS, self::COOLDOWN_SKIPS];
    public const KEEP_DAYS = 100;

    public function __construct(private readonly DatabaseConnection $database, private readonly ClockInterface $clock)
    {
    }

    /** Adds one to a counter. Never throws for a database problem: a usage row must not cost the call it counts. */
    public function record(string $service, string $provider, string $model, string $counter): void
    {
        if (! in_array($counter, self::COUNTERS, true) || ! in_array($service, [CallGate::AI, CallGate::OCR], true)) {
            throw new InvalidArgumentException('Unknown usage counter.');
        }
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        try {
            $table = $this->table();
            $this->write($this->database->prepare(
                "INSERT INTO {$table} (usage_date, service, provider, model, {$counter}, updated_at) VALUES (%s, %s, %s, %s, 1, %s)"
                . " ON DUPLICATE KEY UPDATE {$counter} = {$counter} + 1, updated_at = VALUES(updated_at)",
                $now->format('Y-m-d'),
                $service,
                self::cut($provider, 50),
                self::cut($model, 100),
                $now->format('Y-m-d H:i:s')
            ));
            $this->write($this->database->prepare(
                "DELETE FROM {$table} WHERE usage_date < %s",
                $now->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d')
            ));
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Provider usage was not recorded: ' . $failure->getMessage());
        }
    }

    /**
     * The last $days UTC days (today included), newest first.
     *
     * @return list<array{usage_date: string, service: string, provider: string, model: string, calls: int, failures: int, timeouts: int, rate_limited: int, cap_hits: int, cooldown_skips: int}>
     */
    public function report(int $days): array
    {
        if ($days < 1 || $days > self::KEEP_DAYS) {
            throw new InvalidArgumentException('The usage report covers 1 to ' . self::KEEP_DAYS . ' days.');
        }
        $since = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $rows = $this->database->getResults($this->database->prepare(
            'SELECT usage_date, service, provider, model, ' . implode(', ', self::COUNTERS) . ' FROM ' . $this->table()
            . ' WHERE usage_date >= %s ORDER BY usage_date DESC, service ASC, provider ASC, model ASC LIMIT 1000',
            $since
        ));

        return array_map(static function (array $row): array {
            $clean = [
                'usage_date' => (string) ($row['usage_date'] ?? ''),
                'service' => (string) ($row['service'] ?? ''),
                'provider' => (string) ($row['provider'] ?? ''),
                'model' => (string) ($row['model'] ?? ''),
            ];
            foreach (self::COUNTERS as $counter) {
                $clean[$counter] = (int) ($row[$counter] ?? 0);
            }

            return $clean;
        }, $rows);
    }

    /**
     * The report's rows summed per service, provider and model, busiest first.
     *
     * @param list<array<string, mixed>> $rows from report()
     * @return list<array<string, mixed>>
     */
    public static function totals(array $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $key = $row['service'] . "\0" . $row['provider'] . "\0" . $row['model'];
            $totals[$key] ??= ['service' => $row['service'], 'provider' => $row['provider'], 'model' => $row['model']] + array_fill_keys(self::COUNTERS, 0);
            foreach (self::COUNTERS as $counter) {
                $totals[$key][$counter] += (int) $row[$counter];
            }
        }
        $totals = array_values($totals);
        usort($totals, static fn (array $a, array $b): int => $b[self::CALLS] <=> $a[self::CALLS]);

        return $totals;
    }

    private function write(string $query): void
    {
        $this->database->clearLastError();
        if ($this->database->query($query) === false || $this->database->lastError() !== '') {
            throw new RuntimeException($this->database->lastError() ?: 'query failed');
        }
    }

    private function table(): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The WordPress database prefix is invalid.');
        }

        return '`' . $prefix . 'adct_pi_provider_usage`';
    }

    private static function cut(string $value, int $bytes): string
    {
        $value = trim($value);

        return function_exists('mb_strcut') ? mb_strcut($value, 0, $bytes, 'UTF-8') : substr($value, 0, $bytes);
    }
}
