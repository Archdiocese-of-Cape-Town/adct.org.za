<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Mail;

use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueue;
use ADCT\ParishIntake\Infra\Mail\MailQueueDispatchStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class MailQueueRepositoryTest extends TestCase
{
    public function testRecipientGroupLookupRestoresFingerprintAndThreadHeaders(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $preparedQuery = 'prepared idempotency lookup';
        $fingerprint = str_repeat('a', 64);
        $database->expects(self::once())->method('prefix')->willReturn('wp_');
        $database->expects(self::once())
            ->method('prepare')
            ->with(
                self::stringContains('WHERE recipient = %s AND group_key = %s'),
                'sender@example.test',
                'confirmation:901'
            )
            ->willReturn($preparedQuery);
        $database->expects(self::once())->method('clearLastError');
        $database->expects(self::once())
            ->method('getRow')
            ->with($preparedQuery)
            ->willReturn([
                'id' => '17',
                'recipient' => 'sender@example.test',
                'subject' => 'Preview',
                'body_html' => '<p>Preview</p>',
                'body_text' => 'Preview',
                'priority' => (string) MailPriority::LOGIN_OR_CONFIRMATION->value,
                'group_key' => 'confirmation:901',
                'thread_headers' => '{"in_reply_to":"<inbound@example.test>","references":"<inbound@example.test>"}',
                'payload_fingerprint' => $fingerprint,
                'status' => MailQueueStatus::QUEUED->value,
                'attempts' => '0',
                'next_attempt_at' => null,
                'sent_at' => null,
                'error' => null,
                'created_at' => '2026-10-01 12:00:00',
                'updated_at' => '2026-10-01 12:00:00',
            ]);
        $database->expects(self::once())->method('lastError')->willReturn('');

        $record = (new MailQueueRepository($database))
            ->findByRecipientAndGroupKey(' Sender@Example.Test ', 'confirmation:901');

        self::assertNotNull($record);
        self::assertSame($fingerprint, $record->email->payloadFingerprint);
        self::assertNotNull($record->email->threadHeaders);
        self::assertSame('<inbound@example.test>', $record->email->threadHeaders->inReplyTo);
    }

    public function testGroupKeyLookupReturnsRowsAcrossRecipients(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $preparedQuery = 'prepared group key lookup';
        $row = [
            'id' => '17',
            'recipient' => 'sender@example.test',
            'subject' => 'Preview',
            'body_html' => '<p>Preview</p>',
            'body_text' => 'Preview',
            'priority' => (string) MailPriority::LOGIN_OR_CONFIRMATION->value,
            'group_key' => 'confirmation:901',
            'thread_headers' => null,
            'payload_fingerprint' => str_repeat('a', 64),
            'status' => MailQueueStatus::QUEUED->value,
            'attempts' => '0',
            'next_attempt_at' => null,
            'sent_at' => null,
            'error' => null,
            'created_at' => '2026-10-01 12:00:00',
            'updated_at' => '2026-10-01 12:00:00',
        ];
        $otherRecipientRow = $row;
        $otherRecipientRow['id'] = '18';
        $otherRecipientRow['recipient'] = 'trusted-contact@example.test';
        $database->expects(self::once())->method('prefix')->willReturn('wp_');
        $database->expects(self::once())
            ->method('prepare')
            ->with(
                self::stringContains('WHERE group_key = %s ORDER BY id ASC LIMIT 2'),
                'confirmation:901'
            )
            ->willReturn($preparedQuery);
        $database->expects(self::once())->method('clearLastError');
        $database->expects(self::once())
            ->method('getResults')
            ->with($preparedQuery)
            ->willReturn([$row, $otherRecipientRow]);
        $database->expects(self::once())->method('lastError')->willReturn('');

        $records = (new MailQueueRepository($database))->findAllByGroupKey('confirmation:901');

        self::assertCount(2, $records);
        self::assertSame(
            ['sender@example.test', 'trusted-contact@example.test'],
            array_map(
                static fn (MailQueueRecord $record): string => $record->email->recipient,
                $records
            )
        );
    }

    public function testRecentSuppressedPreviewQueryIsBoundedAndReturnsOnlyTheSafePreviewFields(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $preparedQuery = 'prepared suppressed preview';
        $database->expects(self::once())
            ->method('prefix')
            ->willReturn('wp_');
        $database->expects(self::once())
            ->method('prepare')
            ->with(
                self::stringContains('FROM wp_adct_pi_mail_queue'),
                '',
                MailQueueRepository::SUPPRESSED_PREVIEW_BODY_LIMIT,
                MailQueueStatus::SUPPRESSED->value,
                MailQueueRepository::SUPPRESSED_PREVIEW_LIMIT
            )
            ->willReturn($preparedQuery);
        $database->expects(self::once())
            ->method('clearLastError');
        $database->expects(self::once())
            ->method('getResults')
            ->with($preparedQuery)
            ->willReturn([[
                'id' => '17',
                'recipient' => 'blocked@example.test',
                'subject' => '<script>preview marker</script>',
                'body_preview' => '<img src=x onerror=alert(1)>',
                'updated_at' => '2026-09-25 08:00:00',
            ]]);
        $database->expects(self::once())
            ->method('lastError')
            ->willReturn('');

        $repository = new MailQueueRepository($database);

        self::assertSame([[
            'id' => 17,
            'recipient' => 'blocked@example.test',
            'subject' => '<script>preview marker</script>',
            'body_preview' => '<img src=x onerror=alert(1)>',
            'suppressed_at' => '2026-09-25 08:00:00',
        ]], $repository->findRecentSuppressed());
    }

    public function testPruningUsesTheConfiguredBatchLimitAndQueueTable(): void
    {
        $database = $this->createMock(DatabaseConnection::class);
        $cutoff = new DateTimeImmutable('2026-08-26 00:00:00', new DateTimeZone('UTC'));
        $preparedQuery = 'prepared queue prune';

        $database->expects(self::once())
            ->method('prefix')
            ->willReturn('wp_');
        $database->expects(self::once())
            ->method('prepare')
            ->with(
                self::stringContains('DELETE FROM wp_adct_pi_mail_queue'),
                MailQueueStatus::SENT->value,
                '2026-08-26 00:00:00',
                MailQueue::PRUNE_BATCH_SIZE
            )
            ->willReturn($preparedQuery);
        $database->expects(self::once())
            ->method('clearLastError');
        $database->expects(self::once())
            ->method('query')
            ->with($preparedQuery)
            ->willReturn(7);
        $database->expects(self::once())
            ->method('lastError')
            ->willReturn('');

        $repository = new MailQueueRepository($database);

        self::assertSame(
            7,
            $repository->pruneSentBefore($cutoff, MailQueue::PRUNE_BATCH_SIZE)
        );
    }

    public function testABusyCapLockClaimsNothing(): void
    {
        $database = new MailQueueRecordingDatabase([['acquired' => '0']]);

        $claim = (new MailQueueRepository($database))
            ->claim(5, new DateTimeImmutable('2026-10-01 12:00:00 UTC'), 100, 3600);

        self::assertSame(MailQueueDispatchStatus::LOCK_BUSY, $claim);
        self::assertStringContainsString('GET_LOCK', $database->statements[0]);
        self::assertSame([], $database->writes);
    }

    public function testACapAlreadyUsedUpClaimsNothingAndReleasesTheLock(): void
    {
        $database = new MailQueueRecordingDatabase([
            ['acquired' => '1'],
            $this->row(MailQueueStatus::QUEUED, 0),
            ['reserved_count' => '2'],
            ['released' => '1'],
        ]);

        $claim = (new MailQueueRepository($database))
            ->claim(17, new DateTimeImmutable('2026-10-01 12:00:00 UTC'), 2, 3600);

        self::assertSame(MailQueueDispatchStatus::CAP_REACHED, $claim);
        self::assertSame([], $database->writes);
        self::assertStringContainsString('RELEASE_LOCK', end($database->statements));
    }

    public function testAClaimIsAStatusCheckAndSetUnderTheCapLock(): void
    {
        $database = new MailQueueRecordingDatabase([
            ['acquired' => '1'],
            $this->row(MailQueueStatus::QUEUED, 0),
            ['reserved_count' => '1'],
            ['released' => '1'],
        ]);

        $claim = (new MailQueueRepository($database))
            ->claim(17, new DateTimeImmutable('2026-10-01 12:05:00 UTC'), 2, 3600);

        self::assertInstanceOf(MailQueueRecord::class, $claim);
        self::assertSame(MailQueueStatus::SENDING, $claim->status);
        self::assertSame(1, $claim->attempts);
        self::assertCount(1, $database->writes);
        self::assertStringContainsString('SET status = sending, attempts = attempts + 1', $database->writes[0]);
        self::assertStringContainsString('WHERE id = 17 AND status = queued', $database->writes[0]);
    }

    public function testAFailedSendIsRequeuedOrFailedOnlyWhileTheClaimIsStillCurrent(): void
    {
        $database = new MailQueueRecordingDatabase([]);
        $repository = new MailQueueRepository($database);
        $claim = new MailQueueRecord(
            17,
            new OutboundEmail('parish@example.test', 'Notice', '<p>Notice</p>', 'Notice', MailPriority::APPROVER_OR_CHANGE),
            MailQueueStatus::SENDING,
            2,
            new DateTimeImmutable('2026-10-01 12:00:00 UTC'),
            new DateTimeImmutable('2026-10-01 12:05:00 UTC')
        );
        $failedAt = new DateTimeImmutable('2026-10-01 12:06:00 UTC');

        self::assertTrue($repository->markDeliveryFailure($claim, $failedAt, $failedAt->modify('+120 seconds'), 'wp_mail_returned_false'));
        self::assertTrue($repository->markInterrupted($claim, $failedAt, null));

        $guard = 'WHERE id = 17 AND status = sending AND attempts = 2 AND updated_at = 2026-10-01 12:05:00';
        self::assertStringContainsString('SET status = queued, next_attempt_at = 2026-10-01 12:08:00, sent_at = NULL, error = wp_mail_returned_false', $database->writes[0]);
        self::assertStringContainsString($guard, $database->writes[0]);
        self::assertStringContainsString('SET status = failed, next_attempt_at = NULL, sent_at = NULL, error = delivery_outcome_unknown_after_interruption', $database->writes[1]);
        self::assertStringContainsString($guard, $database->writes[1]);

        $this->expectException(\InvalidArgumentException::class);
        $repository->markDeliveryFailure($claim, $failedAt, null, 'SMTP said: secret');
    }

    public function testEveryQueuedEmailGetsItsOwnRandomMessageId(): void
    {
        $stored = ['message_id' => '<adct-pi.' . str_repeat('ab', 16) . '@example.test>'] + $this->row(MailQueueStatus::QUEUED, 0);
        $database = new MailQueueRecordingDatabase([$stored]);
        $database->nextInsertId = 17;
        $email = new OutboundEmail('parish@example.test', 'Notice', '<p>Notice</p>', 'Notice', MailPriority::APPROVER_OR_CHANGE);

        (new MailQueueRepository($database, 'example.test'))->enqueue($email, MailQueueStatus::QUEUED, new DateTimeImmutable('2026-10-01 12:00:00 UTC'));

        self::assertMatchesRegularExpression('/, <adct-pi\.[a-f0-9]{32}@example\.test>, queued, 0,/', $database->writes[0]);
        self::assertStringContainsString('payload_fingerprint, message_id, status', $database->writes[0]);
    }

    public function testMessageIdLookupBindsOnlyOurOwnIdsAndMapsThem(): void
    {
        $ours = '<adct-pi.' . str_repeat('cd', 16) . '@example.test>';
        $database = new MailQueueRecordingDatabase([]);
        $database->results = [['message_id' => $ours, 'group_key' => 'confirmation:9'] + $this->row(MailQueueStatus::SENT, 1)];
        $repository = new MailQueueRepository($database);

        self::assertSame([], $repository->findByMessageIds(['<someone@else.test>', "<adct-pi.x@y>\r\nBcc: z"]));
        self::assertSame([], $database->statements);

        $records = $repository->findByMessageIds(['<other@mail.test>', $ours, $ours]);

        self::assertCount(1, $records);
        self::assertSame($ours, $records[0]->messageId);
        self::assertSame('confirmation:9', $records[0]->email->groupKey);
        self::assertStringContainsString("WHERE message_id IN ({$ours}) ORDER BY id DESC LIMIT 20", $database->statements[0]);
    }

    /**
     * @return array<string, string|null>
     */
    private function row(MailQueueStatus $status, int $attempts): array
    {
        return [
            'id' => '17',
            'recipient' => 'parish@example.test',
            'subject' => 'Notice',
            'body_html' => '<p>Notice</p>',
            'body_text' => 'Notice',
            'priority' => (string) MailPriority::APPROVER_OR_CHANGE->value,
            'group_key' => null,
            'thread_headers' => null,
            'payload_fingerprint' => null,
            'status' => $status->value,
            'attempts' => (string) $attempts,
            'next_attempt_at' => null,
            'sent_at' => null,
            'error' => null,
            'created_at' => '2026-10-01 12:00:00',
            'updated_at' => '2026-10-01 12:00:00',
        ];
    }
}

/** Interpolates prepared arguments verbatim and answers getRow() from a script, so statements can be read back. */
final class MailQueueRecordingDatabase extends DatabaseConnection
{
    /** @var list<string> */
    public array $statements = [];

    /** @var list<string> */
    public array $writes = [];

    /**
     * @param list<array<string, mixed>|null> $rows
     */
    public function __construct(private array $rows)
    {
    }

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return (string) preg_replace_callback(
            '/%[sd]/',
            static function () use (&$arguments): string {
                return (string) array_shift($arguments);
            },
            $query
        );
    }

    public function query(string $query): int|false
    {
        $this->statements[] = $query;
        $this->writes[] = $query;

        return 1;
    }

    public function getRow(string $query): ?array
    {
        $this->statements[] = $query;

        return array_shift($this->rows);
    }

    /** @var list<array<string, mixed>> */
    public array $results = [];

    public int $nextInsertId = 0;

    public function getResults(string $query): array
    {
        $this->statements[] = $query;

        return $this->results;
    }

    public function escapeLike(string $text): string
    {
        return $text;
    }

    public function insertId(): int
    {
        return $this->nextInsertId;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return '';
    }
}
