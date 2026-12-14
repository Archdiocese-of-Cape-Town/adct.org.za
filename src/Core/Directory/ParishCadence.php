<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Directory;

use DateTimeImmutable;
use DateTimeZone;

/**
 * ADR 0030: when a parish is overdue. A parish expects news every `expected_cadence_days` (null = the site
 * default, 0 = not monitored), counted from the last message or portal submission, or from when the parish was
 * added if it has never been heard from. Times are UTC `Y-m-d H:i:s` strings, as stored.
 */
final class ParishCadence
{
    public const SORTS = ['name', 'deanery', 'cadence', 'last_received', 'days_overdue', 'last_reminder', 'last_follow_up'];

    /** The cadence that applies, or null when the parish is not monitored. */
    public static function days(mixed $stored, int $default): ?int
    {
        if ($stored === null || $stored === '') {
            return $default > 0 ? $default : null;
        }
        $days = (int) $stored;

        return $days > 0 ? $days : null;
    }

    public static function dueAt(?string $lastReceivedAt, string $createdAt, int $days): DateTimeImmutable
    {
        $from = $lastReceivedAt !== null && $lastReceivedAt !== '' ? $lastReceivedAt : $createdAt;

        return self::utc($from)->modify('+' . $days . ' days');
    }

    /** Whole days past the due time; 0 means due today, a negative number not yet due. */
    public static function daysOverdue(DateTimeImmutable $dueAt, DateTimeImmutable $now): int
    {
        $seconds = $now->getTimestamp() - $dueAt->getTimestamp();

        return $seconds < 0 ? -1 - intdiv(-$seconds - 1, 86400) : intdiv($seconds, 86400);
    }

    /**
     * The monitored parishes that are past due, each with `cadence_days`, `due_at` and `days_overdue` added.
     *
     * @param list<array<string, mixed>> $parishes rows with expected_cadence_days, last_received_at, created_at
     * @return list<array<string, mixed>>
     */
    public static function overdue(array $parishes, DateTimeImmutable $now, int $defaultDays): array
    {
        $overdue = [];
        foreach ($parishes as $parish) {
            $days = self::days($parish['expected_cadence_days'] ?? null, $defaultDays);
            if ($days === null) {
                continue;
            }
            $last = isset($parish['last_received_at']) ? (string) $parish['last_received_at'] : null;
            $dueAt = self::dueAt($last, (string) ($parish['created_at'] ?? ''), $days);
            $late = self::daysOverdue($dueAt, $now);
            if ($late >= 0) {
                $overdue[] = ['cadence_days' => $days, 'due_at' => $dueAt->format('Y-m-d H:i:s'), 'days_overdue' => $late] + $parish;
            }
        }

        return $overdue;
    }

    /** At most one reminder per cadence period, and never closer together than the minimum gap. */
    public static function reminderAllowed(?string $lastReminderAt, int $cadenceDays, int $minimumGapDays, DateTimeImmutable $now): bool
    {
        if ($lastReminderAt === null || $lastReminderAt === '') {
            return true;
        }
        $gap = max($cadenceDays, $minimumGapDays);

        return self::utc($lastReminderAt)->modify('+' . $gap . ' days') <= $now;
    }

    /**
     * Sorts report rows by one of SORTS; ties fall back to the parish name. Missing dates sort first ascending.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function sort(array $rows, string $key, bool $descending): array
    {
        $column = match ($key) {
            'deanery' => 'deanery_name',
            'cadence' => 'cadence_days',
            'last_received' => 'last_received_at',
            'last_reminder' => 'last_reminder_at',
            'last_follow_up' => 'last_follow_up_at',
            'name' => 'name',
            default => 'days_overdue',
        };
        usort($rows, static function (array $a, array $b) use ($column, $descending): int {
            $left = $a[$column] ?? null;
            $right = $b[$column] ?? null;
            $order = is_int($left) || is_int($right)
                ? (int) $left <=> (int) $right
                : strcasecmp((string) $left, (string) $right);
            $order = $descending ? -$order : $order;

            return $order !== 0 ? $order : strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $rows;
    }

    private static function utc(string $time): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new DateTimeZone('UTC'));

        return $parsed instanceof DateTimeImmutable ? $parsed : new DateTimeImmutable('@0');
    }
}
