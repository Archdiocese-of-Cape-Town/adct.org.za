<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Directory\FollowUpRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FollowUpRepositoryTest extends TestCase
{
    /** @var list<array{sql: string, args: list<mixed>}> */
    private array $prepared = [];

    public function testAReminderIsAppendedToTheFollowUpTable(): void
    {
        $this->record(5, 'candidate 12');

        self::assertCount(1, $this->prepared);
        self::assertStringContainsString(
            'INSERT INTO `wp_adct_pi_follow_ups`',
            $this->prepared[0]['sql']
        );
        self::assertSame(
            [5, 'approval_reminder', 'email'],
            array_slice($this->prepared[0]['args'], 0, 3)
        );
        self::assertContains('candidate 12', $this->prepared[0]['args']);
    }

    public function testTheRecordedTimestampComesFromTheInjectedClockInUtc(): void
    {
        $this->record(5);

        // 08:00 Africa/Johannesburg is 06:00 UTC.
        self::assertContains('2026-09-24 06:00:00', $this->prepared[0]['args']);
    }

    public function testAnExplicitSentTimeAndOutcomeAreStored(): void
    {
        $this->record(5, 'candidate 12', '2026-09-24 05:59:00', 'queued');

        self::assertContains('2026-09-24 05:59:00', $this->prepared[0]['args']);
        self::assertContains('queued', $this->prepared[0]['args']);
    }

    public function testAFollowUpWithoutAParishIsStoredAsNullRatherThanAsZero(): void
    {
        (new FollowUpRepository($this->database(), $this->clock()))->record(
            null,
            FollowUpRepository::KIND_APPROVAL_REMINDER,
            FollowUpRepository::CHANNEL_EMAIL,
            'candidate 12'
        );

        // A %d placeholder would have $wpdb substitute 0 for the null and
        // attribute the follow-up to a parish that does not exist.
        self::assertStringContainsString(
            'VALUES (NULL,%s,%s,%s,%s,%s,%s,%s)',
            $this->prepared[0]['sql']
        );
        self::assertStringNotContainsString('%d', $this->prepared[0]['sql']);
        self::assertSame(
                    ['approval_reminder', 'email', '2026-09-24 06:00:00', null, 'candidate 12'],
                    array_slice($this->prepared[0]['args'], 0, 5)
        );
    }

    public function testAPrishedFollowUpNeverSubstitutesZeroForTheParishColumn(): void
    {
        $this->record(5);

        self::assertStringContainsString(
            'VALUES (%d,%s,%s,%s,%s,%s,%s,%s)',
            $this->prepared[0]['sql']
        );
        self::assertSame(5, $this->prepared[0]['args'][0]);
    }

    #[DataProvider('invalidRows')]
    public function testAnUnusableRowIsRejectedBeforeItReachesTheDatabase(
        int $parishId,
        string $kind,
        string $channel
    ): void {
        $database = $this->database();
        $database->expects(self::never())->method('query');
        $database->expects(self::never())->method('prepare');

        $this->expectException(InvalidArgumentException::class);

        (new FollowUpRepository($database, $this->clock()))->record($parishId, $kind, $channel);
    }

    public static function invalidRows(): iterable
    {
        yield 'zero parish' => [0, FollowUpRepository::KIND_APPROVAL_REMINDER, 'email'];
        yield 'negative parish' => [-3, FollowUpRepository::KIND_APPROVAL_REMINDER, 'email'];
        yield 'unknown kind' => [5, 'parish_nudge', 'email'];
        yield 'unknown channel' => [5, FollowUpRepository::KIND_APPROVAL_REMINDER, 'sms'];
    }

    public function testAManualFollowUpNeedsAParishAndAListedOutcome(): void
    {
        $repository = new FollowUpRepository($this->database(), $this->clock());
        $repository->record(5, FollowUpRepository::KIND_MANUAL, 'phone', 'Spoke to the secretary', null, 'events_promised');

        self::assertSame([5, 'manual', 'phone', '2026-09-24 06:00:00', 'events_promised', 'Spoke to the secretary'], array_slice($this->prepared[0]['args'], 0, 6));
        foreach ([[5, 'made_up'], [5, null], [null, 'reached']] as [$parishId, $outcome]) {
            try {
                $repository->record($parishId, FollowUpRepository::KIND_MANUAL, 'visit', null, null, $outcome);
                self::fail('A manual follow-up without a parish or outcome was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(1, $this->prepared);
    }

    public function testTheParishLogAndTheReportSummaryAreReadNewestFirst(): void
    {
        $database = $this->database();
        $database->method('getResults')->willReturnCallback(static fn (string $sql): array => match (true) {
            str_contains($sql, 'MAX(sent_at) AS last_reminder_at') => [['parish_id' => '5', 'last_reminder_at' => '2026-09-01 06:00:00']],
            str_contains($sql, 'JOIN') => [
                ['parish_id' => '5', 'kind' => 'manual', 'channel' => 'phone', 'sent_at' => '2026-09-10 06:00:00', 'outcome' => 'no_answer', 'note' => null],
                ['parish_id' => '8', 'kind' => 'inactivity_reminder', 'channel' => 'email', 'sent_at' => '2026-09-11 06:00:00', 'outcome' => 'queued', 'note' => null],
            ],
            default => [['id' => '3', 'kind' => 'manual']],
        });
        $repository = new FollowUpRepository($database, $this->clock());

        self::assertSame([['id' => '3', 'kind' => 'manual']], $repository->forParish(5));
        self::assertStringContainsString('WHERE parish_id = %d ORDER BY sent_at DESC, id DESC LIMIT %d', $this->prepared[0]['sql']);
        self::assertSame([5, 50], $this->prepared[0]['args']);
        self::assertSame([], $repository->forParish(0));

        $summary = $repository->summaryByParish();
        self::assertSame('2026-09-01 06:00:00', $summary[5]['last_reminder_at']);
        self::assertSame('no_answer', $summary[5]['latest']['outcome']);
        self::assertNull($summary[8]['last_reminder_at']);
        self::assertSame('queued', $summary[8]['latest']['outcome']);
        self::assertSame(['inactivity_reminder'], $this->prepared[1]['args']);
        self::assertSame(['inactivity_reminder', 'manual'], $this->prepared[2]['args']);
    }

    public function testLabelsTurnStoredValuesIntoWords(): void
    {
        self::assertSame('Reminder email', FollowUpRepository::label('inactivity_reminder'));
        self::assertSame('Nobody to email', FollowUpRepository::label('no_recipient'));
        self::assertSame('Events promised', FollowUpRepository::label('events_promised'));
        self::assertSame('Phone call', FollowUpRepository::label('phone'));
        self::assertSame('', FollowUpRepository::label(null));
    }

    public function testAFailedWriteIsReportedRatherThanSwallowed(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('prefix')->willReturn('wp_');
        $database->method('prepare')->willReturnCallback(static fn (string $sql): string => $sql);
        $database->method('query')->willReturn(false);
        $database->method('lastError')->willReturn('table is full');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The follow-up could not be recorded.');

        (new FollowUpRepository($database, $this->clock()))->record(
            5,
            FollowUpRepository::KIND_APPROVAL_REMINDER,
            FollowUpRepository::CHANNEL_EMAIL
        );
    }

    public function testTheTablePrefixIsValidatedBeforeItReachesTheStatement(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('prefix')->willReturn('wp_; DROP TABLE');
        $database->expects(self::never())->method('query');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The database prefix is invalid.');

        (new FollowUpRepository($database, $this->clock()))->record(
            5,
            FollowUpRepository::KIND_APPROVAL_REMINDER,
            FollowUpRepository::CHANNEL_EMAIL
        );
    }

    public function testTheConstructorReachesForNoDatabaseSoItBootsWithoutWordPress(): void
    {
        // The release bootstrap check constructs the plugin with no WordPress
        // loaded, so building the repository must not touch the database.
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects(self::never())->method('prefix');

        new FollowUpRepository($database, $this->clock());
    }

    private function record(int $parishId, ?string $note = null, ?string $sentAt = null, ?string $outcome = null): void
    {
        (new FollowUpRepository($this->database(), $this->clock()))->record(
            $parishId,
            FollowUpRepository::KIND_APPROVAL_REMINDER,
            FollowUpRepository::CHANNEL_EMAIL,
            $note,
            $sentAt,
            $outcome
        );
    }

    private function database(): DatabaseConnection
    {
        $this->prepared = [];

        $database = $this->createMock(DatabaseConnection::class);
        $database->method('prefix')->willReturn('wp_');
        $database->method('lastError')->willReturn('');
        $database->method('prepare')->willReturnCallback(
            function (string $sql, mixed ...$args): string {
                $this->prepared[] = ['sql' => $sql, 'args' => array_values($args)];

                return $sql;
            }
        );
        $database->method('query')->willReturn(1);

        return $database;
    }

    private function clock(): ClockInterface
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(
            new DateTimeImmutable('2026-09-24 08:00:00', new DateTimeZone('Africa/Johannesburg'))
        );

        return $clock;
    }
}
