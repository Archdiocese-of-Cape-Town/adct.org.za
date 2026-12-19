<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Directory;

use ADCT\ParishIntake\Core\Directory\ParishCadence;
use ADCT\ParishIntake\Core\Directory\ParishDataValidator;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** ADR 0030: when a parish is overdue, and when it may be reminded again. */
final class ParishCadenceTest extends TestCase
{
    public function testABlankCadenceUsesTheDefaultAndZeroMeansNotMonitored(): void
    {
        self::assertSame(30, ParishCadence::days(null, 30));
        self::assertSame(30, ParishCadence::days('', 30));
        self::assertSame(45, ParishCadence::days('45', 30));
        self::assertNull(ParishCadence::days('0', 30));
        self::assertNull(ParishCadence::days(0, 30));
    }

    public function testAParishNeverHeardFromCountsFromWhenItWasAdded(): void
    {
        self::assertSame('2026-02-01 08:00:00', ParishCadence::dueAt(null, '2026-01-02 08:00:00', 30)->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-03 10:00:00', ParishCadence::dueAt('2026-02-01 10:00:00', '2026-01-02 08:00:00', 30)->format('Y-m-d H:i:s'));
    }

    public function testDaysOverdueCountsWholeDaysEitherSideOfTheDueTime(): void
    {
        $due = new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('UTC'));

        self::assertSame(0, ParishCadence::daysOverdue($due, $due));
        self::assertSame(0, ParishCadence::daysOverdue($due, $due->modify('+23 hours')));
        self::assertSame(2, ParishCadence::daysOverdue($due, $due->modify('+2 days +1 hour')));
        self::assertSame(-1, ParishCadence::daysOverdue($due, $due->modify('-1 second')));
        self::assertSame(-2, ParishCadence::daysOverdue($due, $due->modify('-1 day -1 second')));
    }

    public function testOnlyMonitoredParishesPastTheirDueTimeAreOverdue(): void
    {
        $now = new DateTimeImmutable('2026-03-10 12:00:00', new DateTimeZone('UTC'));
        $rows = [
            ['id' => 1, 'name' => 'Late', 'expected_cadence_days' => null, 'last_received_at' => '2026-01-01 00:00:00', 'created_at' => '2025-01-01 00:00:00'],
            ['id' => 2, 'name' => 'Recent', 'expected_cadence_days' => null, 'last_received_at' => '2026-03-01 00:00:00', 'created_at' => '2025-01-01 00:00:00'],
            ['id' => 3, 'name' => 'Unmonitored', 'expected_cadence_days' => '0', 'last_received_at' => null, 'created_at' => '2025-01-01 00:00:00'],
            ['id' => 4, 'name' => 'Weekly', 'expected_cadence_days' => '7', 'last_received_at' => '2026-03-01 00:00:00', 'created_at' => '2025-01-01 00:00:00'],
            ['id' => 5, 'name' => 'New', 'expected_cadence_days' => null, 'last_received_at' => null, 'created_at' => '2026-03-01 00:00:00'],
        ];

        $overdue = ParishCadence::overdue($rows, $now, 30);

        self::assertSame([1, 4], array_column($overdue, 'id'));
        self::assertSame(['cadence_days' => 30, 'due_at' => '2026-01-31 00:00:00', 'days_overdue' => 38], array_slice($overdue[0], 0, 3));
        self::assertSame(2, $overdue[1]['days_overdue']);
    }

    public function testAReminderWaitsForTheLongerOfTheCadenceAndTheMinimumGap(): void
    {
        $now = new DateTimeImmutable('2026-03-10 12:00:00', new DateTimeZone('UTC'));

        self::assertTrue(ParishCadence::reminderAllowed(null, 30, 14, $now));
        self::assertFalse(ParishCadence::reminderAllowed('2026-02-20 12:00:00', 30, 14, $now));
        self::assertTrue(ParishCadence::reminderAllowed('2026-02-08 12:00:00', 30, 14, $now));
        // A weekly parish is still held to the 14-day gap.
        self::assertFalse(ParishCadence::reminderAllowed('2026-03-01 12:00:00', 7, 14, $now));
        self::assertTrue(ParishCadence::reminderAllowed('2026-02-24 12:00:00', 7, 14, $now));
    }

    public function testTheReportSortsByAnyColumnWithTheNameBreakingTies(): void
    {
        $rows = [
            ['name' => 'Bravo', 'days_overdue' => 5, 'last_received_at' => '2026-01-02 00:00:00'],
            ['name' => 'alpha', 'days_overdue' => 5, 'last_received_at' => null],
            ['name' => 'Charlie', 'days_overdue' => 40, 'last_received_at' => '2026-01-01 00:00:00'],
        ];

        self::assertSame(['Charlie', 'alpha', 'Bravo'], array_column(ParishCadence::sort($rows, 'days_overdue', true), 'name'));
        self::assertSame(['alpha', 'Bravo', 'Charlie'], array_column(ParishCadence::sort($rows, 'name', false), 'name'));
        self::assertSame(['alpha', 'Charlie', 'Bravo'], array_column(ParishCadence::sort($rows, 'last_received', false), 'name'));
        self::assertSame(['Charlie', 'alpha', 'Bravo'], array_column(ParishCadence::sort($rows, 'unknown', true), 'name'));
    }

    public function testTheParishFormAcceptsZeroAndBlankButNotOtherValues(): void
    {
        $validate = static fn (string $cadence): array => (new ParishDataValidator())->validate(
            ['slug' => 'st-mary', 'name' => 'St Mary', 'kind' => 'parish', 'is_mother_parish' => 'yes', 'expected_cadence_days' => $cadence],
            [],
            []
        )->errors;
        $message = 'Expected cadence must be a whole number from 0 to 65535 days.';

        self::assertNotContains($message, $validate('0'));
        self::assertNotContains($message, $validate(''));
        self::assertNotContains($message, $validate('30'));
        self::assertContains($message, $validate('-1'));
        self::assertContains($message, $validate('weekly'));
        self::assertContains($message, $validate('65536'));
    }
}
