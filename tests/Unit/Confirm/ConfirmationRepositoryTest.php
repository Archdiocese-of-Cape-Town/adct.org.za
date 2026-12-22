<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ConfirmationOutcome;
use ADCT\ParishIntake\Confirm\ConfirmationReason;
use ADCT\ParishIntake\Confirm\ConfirmationRepository;
use ADCT\ParishIntake\Confirm\ConfirmationResult;
use ADCT\ParishIntake\Confirm\ResendCooldown;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ingestion\PermanentInboundHeaderReadException;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Review\ReviewQueueRepository;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfirmationRepositoryTest extends TestCase
{
    private const RAW = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.eml';

    /** @var list<array{string, list<mixed>}> */
    private array $prepared = [];

    /** @var array<string, array<string, mixed>|null> first matching query fragment => row */
    private array $rows = [];

    /** @var list<array<int, array<string, mixed>>> results, served in order */
    private array $results = [];

    private string $lastError = '';

    public function testLoadsEveryDraftCandidateAndResolvesATrustedReplyToFromTheStoredHeaders(): void
    {
        $this->rows = ['SELECT m.id' => $this->message(self::RAW), 'post_title' => ['post_title' => 'Parish market']];
        $this->results = [[
            ['id' => '101', 'fields' => '{"title":"Harvest lunch","field_confidence":{"fields":{}}}', 'recurrence' => '{}', 'confidence' => '0.910', 'notes' => '[]'],
            ['id' => '102', 'fields' => '{"title":"Evening prayer"}', 'recurrence' => null, 'confidence' => '0.820', 'notes' => '["x"]', 'match_kind' => 'update', 'match_event_id' => '55'],
        ]];
        $batch = $this->repository("Reply-To: Parish office <trusted@example.test>\r\nMessage-ID: <inbound-901@example.test>\r\n")->nextPending();

        self::assertNotNull($batch);
        self::assertSame([901, 4, 'trusted@example.test', SenderTrust::VERIFIED, SenderTrust::UNKNOWN, '<inbound-901@example.test>', false],
            [$batch->messageId, $batch->sourceId, $batch->replyToEmail, $batch->replyToTrust, $batch->senderTrust, $batch->originalMessageId, $batch->automatedOrList]);
        self::assertSame(['Harvest lunch', 'Evening prayer'], array_map(static fn ($c): string => $c->fields['title'], $batch->candidates));
        self::assertSame(['fields' => []], $batch->candidates[0]->fieldConfidence);
        self::assertSame(['update', 'Parish market', ['x']], [$batch->candidates[1]->matchKind, $batch->candidates[1]->matchTitle, $batch->candidates[1]->notes]);
        self::assertSame('2026-10-01 12:00:00 Africa/Johannesburg', $batch->receivedAt->format('Y-m-d H:i:s e'));
    }

    public function testAMessageWithOnlyRepeatsComesBackEmptyWithoutReadingItsHeaders(): void
    {
        $this->rows = ['SELECT m.id' => $this->message(null)];
        $this->results = [[], [['id' => '99']]];
        $batch = $this->repository(null)->nextPending();

        self::assertSame([[], ConfirmationReason::DUPLICATE], [$batch?->candidates, $batch?->emptyReason]);

        $this->results = [[], []];
        $this->expectExceptionMessage('no longer has reviewable candidates');
        $this->repository(null)->nextPending();
    }

    public function testListMailIsMarkedAutomatedAndItsOutcomeIsRecordedOnce(): void
    {
        $this->rows = ['SELECT m.id' => $this->message(self::RAW)];
        $this->results = [[['id' => '101', 'fields' => '{"title":"Harvest lunch"}', 'recurrence' => '{}', 'confidence' => '0.8', 'notes' => '[]']]];
        $repository = $this->repository("List-Id: Parish events <events.example.test>\r\n");
        $batch = $repository->nextPending();
        self::assertTrue($batch?->automatedOrList);

        $repository->recordResult(
            901,
            new ConfirmationResult(ConfirmationOutcome::SUPPRESSED, ConfirmationReason::AUTOMATED_OR_LIST),
            new DateTimeImmutable('2026-10-01 12:30:00', new DateTimeZone('Africa/Johannesburg'))
        );

        [$sql, $arguments] = $this->prepared[2];
        self::assertStringContainsString('confirmation_status = %s, confirmation_reason = %s', $sql);
        self::assertStringContainsString('AND confirmation_status IS NULL', $sql);
        self::assertSame(['suppressed', 'automated_or_list', '2026-10-01 10:30:00', 901, 'parsed'], $arguments);
    }

    public function testARetryMayOnlyRecordTheSameOutcome(): void
    {
        $result = new ConfirmationResult(ConfirmationOutcome::SENT, null, 17);
        $this->rows = ['SELECT confirmation_status' => ['confirmation_status' => 'sent', 'confirmation_reason' => null]];
        $this->repository(null, updated: 0)->recordResult(901, $result, new DateTimeImmutable());
        self::assertStringContainsString('confirmation_reason = NULL', $this->prepared[0][0]);

        $this->rows = ['SELECT confirmation_status' => ['confirmation_status' => 'failed', 'confirmation_reason' => 'queue_conflict']];
        $this->expectExceptionMessage('changed before it could be recorded');
        $this->repository(null, updated: 0)->recordResult(901, $result, new DateTimeImmutable());
    }

    public function testMissingOrUnreadableHeadersEmptyTheBatchSoTheFailureIsRecorded(): void
    {
        foreach ([[null, null], [self::RAW, new PermanentInboundHeaderReadException('The file is missing.')], [self::RAW, "Not a header\r\n"]] as [$path, $headers]) {
            $this->rows = ['SELECT m.id' => $this->message($path)];
            $this->results = [[['id' => '101', 'fields' => '{"title":"Event"}', 'recurrence' => '{}', 'confidence' => '0.9', 'notes' => '[]']]];
            $batch = $this->repository($headers)->nextPending();

            self::assertSame([901, [], ConfirmationReason::RAW_MESSAGE_UNAVAILABLE], [$batch?->messageId, $batch?->candidates, $batch?->emptyReason]);
        }
    }

    public function testTransientStorageAndDatabaseFailuresStayRetryable(): void
    {
        $this->rows = ['SELECT m.id' => $this->message(self::RAW)];
        $this->results = [[['id' => '101', 'fields' => '{}', 'recurrence' => '{}', 'confidence' => '0.9', 'notes' => '[]']]];
        try {
            $this->repository(new RuntimeException('Temporary storage interruption.'))->nextPending();
            self::fail('A transient storage failure was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('Temporary storage interruption.', $failure->getMessage());
        }

        $this->lastError = 'Temporary database interruption.';
        $this->expectExceptionMessage('A pending event confirmation preview could not be selected.');
        $this->repository(null)->nextPending();
    }

    /** The booking applies the actor's own scope and role: a dean is not booked as a reviewer. */
    public function testAResendIsBookedInTheActorsScopeAndBuiltFromTheCandidatesCurrentFields(): void
    {
        $this->rows = [
            'FOR UPDATE' => ['id' => 101, 'message_id' => 901],
            'SELECT created_at' => null,
            'INNER JOIN' => ['candidate_id' => '101', 'fields' => '{"title":"Corrected title"}', 'recurrence' => null, 'confidence' => '0.9', 'notes' => '[]', 'status' => 'awaiting_approval'] + $this->message(null),
        ];
        $batch = $this->repository(null)->claimResend(101, 7, 'dean@example.test', false, new DateTimeImmutable('2026-10-12 09:15:00'), 3600);

        self::assertSame([901, 'Corrected title', null], [$batch->messageId, $batch->candidates[0]->fields['title'], $batch->originalMessageId]);
        self::assertTrue($batch->partial, 'a resend shows one draft, so it offers no Confirm all');
        $lock = $this->preparedLike('FOR UPDATE');
        self::assertStringContainsString('a.wp_user_id = %d', $lock[0]);
        self::assertSame(7, $lock[1][array_key_last($lock[1]) - 0]);
        $audit = $this->preparedLike('INSERT INTO');
        self::assertSame(['dean@example.test', 'candidate_confirmation_resent', 'event_candidate', 101], array_slice($audit[1], 0, 4));
        self::assertStringContainsString('"role":"dean"', $audit[1][4]);
    }

    public function testAResendNeedsSavedFieldsAndIsRefusedInsideTheCooldown(): void
    {
        $this->rows = ['FOR UPDATE' => ['id' => 101, 'message_id' => 901], 'SELECT created_at' => null, 'INNER JOIN' => ['candidate_id' => '101', 'fields' => '', 'confidence' => '0.9', 'notes' => '[]'] + $this->message(null)];
        try {
            $this->repository(null)->claimResend(101, 7, 'reviewer@example.test', true, new DateTimeImmutable(), 3600);
            self::fail('A candidate with nothing saved was resent.');
        } catch (DomainException $refusal) {
            self::assertSame('This event has no saved details to send yet.', $refusal->getMessage());
        }

        $this->rows['SELECT created_at'] = ['created_at' => '2026-10-12 07:00:00'];
        $this->expectException(ResendCooldown::class);
        $this->repository(null)->claimResend(101, 7, 'reviewer@example.test', true, new DateTimeImmutable('2026-10-12 07:30:00', new DateTimeZone('UTC')), 3600);
    }

    /** @return array<string, mixed> */
    private function message(?string $rawPath): array
    {
        return [
            'id' => '901',
            'source_id' => '4',
            'sender_email' => 'sender@example.test',
            'sender_name' => 'Example Sender',
            'subject' => 'Event notice',
            'received_at' => '2026-10-01 12:00:00',
            'raw_path' => $rawPath,
            'is_auto_reply' => '0',
        ];
    }

    /** @return array{string, list<mixed>} */
    private function preparedLike(string $fragment): array
    {
        foreach ($this->prepared as $prepared) {
            if (str_contains($prepared[0], $fragment)) {
                return $prepared;
            }
        }
        self::fail('No query contained ' . $fragment);
    }

    /** @param string|\Throwable|null $headers the stored header block, or what reading it throws */
    private function repository(string|\Throwable|null $headers, int $updated = 1): ConfirmationRepository
    {
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('prefix')->willReturn('wp_');
        $database->method('prepare')->willReturnCallback(function (string $sql, mixed ...$arguments): string {
            $this->prepared[] = [$sql, $arguments];

            return $sql;
        });
        $database->method('lastError')->willReturnCallback(fn (): string => $this->lastError);
        $database->method('getRow')->willReturnCallback(function (string $sql): ?array {
            foreach ($this->rows as $fragment => $row) {
                if (str_contains($sql, $fragment)) {
                    return $row;
                }
            }

            return null;
        });
        $database->method('getResults')->willReturnCallback(fn (): array => array_shift($this->results) ?? []);
        $database->method('query')->willReturnCallback(static fn (string $sql): int => str_starts_with($sql, 'UPDATE') ? $updated : 1);
        $contacts = $this->createStub(ParishContactRepository::class);
        $contacts->method('findByEmail')->willReturnCallback(
            static fn (string $email): array => $email === 'trusted@example.test' ? [['parish_id' => 4, 'trust' => SenderTrust::VERIFIED]] : []
        );
        $storage = $this->createMock(PrivateStorage::class);
        $storage->expects($headers === null ? self::never() : self::atMost(1))->method('readHeaderBlock')
            ->willReturnCallback(static fn (): string => $headers instanceof \Throwable ? throw $headers : (string) $headers);
        $queue = new ReviewQueueRepository($database, ConfirmDoubles::clock('2026-10-12 09:15:00'));

        return new ConfirmationRepository($database, $contacts, $storage, reviewQueue: static fn (): ReviewQueueRepository => $queue);
    }
}
