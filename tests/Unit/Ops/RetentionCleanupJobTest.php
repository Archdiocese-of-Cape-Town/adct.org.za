<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Ops;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Jobs\JobLock;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
use ADCT\ParishIntake\Infra\Jobs\JobState;
use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\Imap\MailboxMoveReceipt;
use ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\ProcessedMailboxMessageStore;
use ADCT\ParishIntake\Ops\RetentionCleanupJob;
use ADCT\ParishIntake\Ops\RetentionSettings;
use ADCT\ParishIntake\Ops\RetentionStore;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../Support/WordPressOptionsStubs.php';

/**
 * The daily retention job and the store it runs through, against an in-memory database that keeps
 * transactions: what is removed, in what order, and what survives each kind of failure.
 *
 * The clock reads 2026-09-24 23:00:00 UTC, so with 30-day raw retention the received-at cutoff is
 * 2026-08-25 23:00:00 and the stored floor is the clock itself.
 */
final class RetentionCleanupJobTest extends TestCase
{
    private const NOW = '2026-09-24 23:00:00';
    private const OLD = '2026-08-01 00:00:00';

    private RetentionTestDatabase $database;
    private RetentionTestStorage $storage;
    private RetentionProcessedMailboxMessageStore $processed;
    private RetentionMailbox $mailbox;
    /** @var list<MailboxSettings> */
    private array $mailboxes = [];

    protected function setUp(): void
    {
        new_options_database();
        $GLOBALS['adct_ops_log'] = [];
        $this->database = new RetentionTestDatabase();
        $this->storage = new RetentionTestStorage();
        $this->processed = new RetentionProcessedMailboxMessageStore();
        $this->mailbox = new RetentionMailbox([]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['adct_ops_log']);
    }

    public function testNothingRunsWhileTheSettingsAreInvalidOrNothingIsSwitchedOn(): void
    {
        $invalid = RetentionSettings::fromValues('1', '0', '0', '30');
        self::assertSame('Raw-data retention is enabled, but the retention period must be at least 1 day.', $invalid->configurationError());
        self::assertSame(
            'Processed-folder pruning is enabled, but the retention period must be at least 1 day.',
            RetentionSettings::fromValues('0', '30', '1', '0')->configurationError()
        );

        foreach ([$invalid, RetentionSettings::fromValues('0', '30', '0', '30')] as $settings) {
            $job = $this->job($settings);
            self::assertNull($job->processNext(null));
            self::assertFalse($job->isDue(new DateTimeImmutable(), JobState::empty()));
        }
    }

    /**
     * A message keeps its files while a candidate from it is still live, while it is not terminal, and until
     * both its stored floor and the configured age have passed. Its attachments go with it.
     */
    public function testRawCleanupRemovesOnlyTerminalMessagesPastBothCutoffsWithTheirAttachments(): void
    {
        $this->database->message(1, 'parsed');
        $this->database->message(2, 'parsed');
        $this->database->candidates[2] = ['rejected', 'awaiting_approval'];
        $this->database->message(3, 'failed');
        $this->database->message(4, 'ignored', retentionUntil: '2026-09-24 23:00:01');
        $this->database->message(5, 'skipped', receivedAt: '2026-08-25 23:00:01');
        $this->database->message(6, 'skipped', retentionUntil: self::NOW, receivedAt: '2026-08-25 23:00:00');
        $this->database->attachment(10, 1, self::file('a', 'pdf'));
        $this->database->attachment(11, 1, 'adct-source-poster.jpg');
        $this->database->attachment(12, 2, self::file('b', 'jpg'));

        $result = $this->job(RetentionSettings::fromValues('1', '30', '0', '30'))->processNext(null);

        self::assertTrue($result?->isComplete());
        self::assertSame([1, 6], $this->database->cleared());
        self::assertSame([self::file('1'), self::file('a', 'pdf'), self::file('6')], $this->storage->deleted);
        self::assertNull($this->database->messages[1]['body_text']);
        self::assertSame(['', ''], array_column(array_slice($this->database->attachments, 0, 2), 'storage_path'));
        self::assertNull($this->database->attachments[10]['extracted_text']);
        self::assertSame(self::file('b', 'jpg'), $this->database->attachments[12]['storage_path']);
        self::assertSame('body 2', $this->database->messages[2]['body_text']);
    }

    /**
     * Review finding: only four statuses counted as live, so a candidate waiting for a reviewer's duplicate decision (or a
     * failed one awaiting retry) lost its raw message and poster image. A duplicate nobody can decide does not hold files.
     */
    public function testRawCleanupKeepsFilesForEveryCandidateAPersonCanStillDecideOrRetry(): void
    {
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->database->message($id, 'parsed');
        }
        $this->database->candidates = [1 => ['duplicate'], 2 => ['failed'], 3 => ['duplicate_unlisted'], 4 => ['published', 'rejected', 'expired', 'superseded'], 5 => ['approved']];

        self::assertTrue($this->job(RetentionSettings::fromValues('1', '30', '0', '30'))->processNext(null)?->isComplete());

        self::assertSame([3, 4], $this->database->cleared());
    }

    /** ADR 0037: a poster uploaded on My events has no message, so its own age and its event's state decide. */
    public function testAnUploadedPosterGoesOnceItIsOldAndItsEventIsDecided(): void
    {
        $this->database->uploads = [
            20 => ['storage_path' => self::file('c', 'jpg'), 'created_at' => self::OLD, 'status' => 'published'],
            21 => ['storage_path' => self::file('d', 'jpg'), 'created_at' => self::OLD, 'status' => 'awaiting_approval'],
            22 => ['storage_path' => self::file('e', 'jpg'), 'created_at' => '2026-08-25 23:00:01', 'status' => 'rejected'],
        ];

        self::assertNull($this->job(RetentionSettings::fromValues('0', '30', '0', '30'))->processNext(null));
        self::assertSame([], $this->storage->deleted, 'Off unless raw-data cleanup is on.');

        self::assertTrue($this->job(RetentionSettings::fromValues('1', '30', '0', '30'))->processNext(null)?->isComplete());
        self::assertSame([self::file('c', 'jpg')], $this->storage->deleted);
        self::assertSame('', $this->database->uploads[20]['storage_path']);
    }

    public function testRawCleanupBatchesAndResumesFromItsCheckpoint(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->database->message($id, 'parsed');
        }

        $job = $this->job(RetentionSettings::fromValues('1', '30', '0', '30'), 2);
        $first = $job->processNext(null);

        self::assertFalse($first?->isComplete());
        self::assertSame(2, json_decode((string) $first->checkpoint(), true)['raw_last_id']);
        self::assertSame([1, 2], $this->database->cleared());

        self::assertTrue($job->processNext($first->checkpoint())?->isComplete());
        self::assertSame([1, 2, 3], $this->database->cleared());
    }

    /**
     * Opt-in, with the boundaries pinned: a token goes 30 days after it expired (inclusive), an audit row only
     * once it is older than 24 months (exclusive).
     */
    public function testTokenAndAuditCleanupAreOptInAndKeepTheirBoundaries(): void
    {
        $this->database->tokens = [1 => '2026-08-25 23:00:00', 2 => '2026-08-25 23:00:01'];
        $this->database->audit = [1 => '2024-09-24 22:59:59', 2 => '2024-09-24 23:00:00', 3 => self::NOW];

        self::assertTrue($this->job(RetentionSettings::fromValues('1', '30', '0', '30'))->processNext(null)?->isComplete());
        self::assertCount(2, $this->database->tokens);
        self::assertCount(3, $this->database->audit);

        $job = $this->job(RetentionSettings::fromValues('0', '30', '0', '30', '1', '1'));
        $step = $job->processNext(null);
        self::assertSame('audit', json_decode((string) $step?->checkpoint(), true)['phase']);
        self::assertTrue($job->processNext($step->checkpoint())?->isComplete());

        self::assertSame([2], array_keys($this->database->tokens));
        self::assertSame([2, 3], array_keys($this->database->audit));
        self::assertStringContainsString('WHERE expires_at <= %s', implode("\n", $this->database->statements));
        self::assertStringContainsString('WHERE created_at < %s', implode("\n", $this->database->statements));
    }

    /** @return iterable<string, array{string}> */
    public static function databaseFailures(): iterable
    {
        yield 'message update' => ['UPDATE `wp_adct_pi_inbound_messages`'];
        yield 'attachment update' => ['UPDATE `wp_adct_pi_attachments`'];
        yield 'commit' => ['COMMIT'];
    }

    /**
     * The fix: the pointers are cleared and committed before any file goes, so a failed or rolled-back
     * transaction leaves the rows and the files exactly as they were, and the next run finishes the job.
     */
    #[DataProvider('databaseFailures')]
    public function testADatabaseFailureRollsBackBeforeAnyFileIsDeleted(string $failingStatement): void
    {
        $this->database->message(1, 'parsed');
        $this->database->attachment(10, 1, self::file('a', 'pdf'));
        $this->database->failOn = $failingStatement;
        $job = $this->job(RetentionSettings::fromValues('1', '30', '0', '30'));

        try {
            $job->processNext(null);
            self::fail('The injected database failure should stop the step.');
        } catch (RuntimeException) {
        }

        self::assertSame('ROLLBACK', end($this->database->statements));
        self::assertSame([], $this->storage->deleted);
        self::assertSame(self::file('1'), $this->database->messages[1]['raw_path']);
        self::assertSame(self::file('a', 'pdf'), $this->database->attachments[10]['storage_path']);

        $this->database->failOn = null;
        self::assertTrue($job->processNext(null)?->isComplete());
        self::assertSame([1], $this->database->cleared());
        self::assertSame([self::file('1'), self::file('a', 'pdf')], $this->storage->deleted);
    }

    public function testAFailedRollbackIsReportedAsSuch(): void
    {
        $this->database->message(1, 'parsed');
        $this->database->failOn = 'UPDATE `wp_adct_pi_inbound_messages`|ROLLBACK';

        $this->expectExceptionMessage('Retention cleanup failed and the database rollback failed.');
        $this->store()->removeMessageFiles(1, self::NOW, '2026-08-25 23:00:00');
    }

    /**
     * The other order: the commit holds, then a file cannot be deleted. The rows stay cleared, the failure is
     * logged, and the file is queued and deleted by the next run.
     */
    public function testAFileThatCannotBeDeletedAfterTheCommitIsLoggedAndRetriedNextRun(): void
    {
        $this->database->message(1, 'parsed');
        $this->database->attachment(10, 1, self::file('a', 'pdf'));
        $this->storage->failing = [self::file('1')];
        $job = $this->job(RetentionSettings::fromValues('1', '30', '0', '30'));

        self::assertTrue($job->processNext(null)?->isComplete());
        self::assertSame([1], $this->database->cleared());
        self::assertSame('', $this->database->attachments[10]['storage_path']);
        self::assertSame([self::file('a', 'pdf')], $this->storage->deleted);
        self::assertSame([self::file('1')], \ADCT\ParishIntake\Ops\get_option(RetentionStore::PENDING_OPTION));
        self::assertCount(1, $GLOBALS['adct_ops_log']);
        self::assertStringContainsString('will be retried (RuntimeException: Disk refused.)', $GLOBALS['adct_ops_log'][0]);

        $this->storage->failing = [];
        self::assertTrue($job->processNext(null)?->isComplete());
        self::assertSame([self::file('a', 'pdf'), self::file('1')], $this->storage->deleted);
        self::assertSame([], \ADCT\ParishIntake\Ops\get_option(RetentionStore::PENDING_OPTION));
        self::assertSame([1], $this->database->cleared());
    }

    public function testAMessageThatStoppedQualifyingBeforeItWasLockedIsLeftAlone(): void
    {
        $this->database->message(1, 'parsed');
        $this->database->candidates[1] = ['draft'];

        self::assertFalse($this->store()->removeMessageFiles(1, self::NOW, '2026-08-25 23:00:00'));
        self::assertSame(['START TRANSACTION', 'COMMIT'], [$this->database->statements[0], end($this->database->statements)]);
        self::assertSame([], $this->storage->deleted);
    }

    public function testProcessedCleanupDeletesOwnedMailInBatchesAndResumesWithTheSameMailbox(): void
    {
        $settings = $this->mailbox([10, 11, 12, 13]);

        foreach ([10, 11, 13] as $uid) {
            $this->processed->add($settings, 17, $uid, new DateTimeImmutable('2026-08-01T00:00:00+00:00'));
        }

        $this->processed->add($settings, 17, 12, new DateTimeImmutable('2026-09-01T00:00:00+00:00'));
        $job = $this->job(RetentionSettings::fromValues('0', '30', '1', '30'), 2);

        $first = $job->processNext(null);
        self::assertFalse($first?->isComplete());
        self::assertSame([10, 11], $this->mailbox->deleted['Processed']);

        self::assertTrue($job->processNext($first->checkpoint())?->isComplete());
        self::assertSame([10, 11, 13], $this->mailbox->deleted['Processed']);
        self::assertSame([12], $this->mailbox->uidsByFolder['Processed'], 'not yet 30 days old');
        self::assertSame([2, 2], array_column($this->processed->lookups, 'limit'));
        self::assertTrue($this->mailbox->closed);
    }

    /** A message moved in by somebody else has no receipt, and a receipt from an old UIDVALIDITY is discarded. */
    public function testProcessedCleanupTouchesOnlyMailItHasACurrentReceiptFor(): void
    {
        $settings = $this->mailbox([50, 150, 300]);
        $this->processed->add($settings, 17, 150, new DateTimeImmutable('2026-08-01T00:00:00+00:00'));
        $this->processed->add($settings, 99, 300, new DateTimeImmutable('2026-08-01T00:00:00+00:00'));

        self::assertTrue($this->job(RetentionSettings::fromValues('0', '30', '1', '30'))->processNext(null)?->isComplete());
        self::assertSame([150], $this->mailbox->deleted['Processed']);
        self::assertSame([50, 300], $this->mailbox->uidsByFolder['Processed']);
        self::assertSame([300], $this->processed->discardedUids);
        self::assertSame([], $this->processed->records);
    }

    /**
     * Review finding: the lowest-numbered mailbox was always worked on first, and an exception from it (no password,
     * unreachable server) ended the whole job with the checkpoint unchanged, so no later mailbox was ever pruned.
     */
    public function testAMailboxThatFailsIsRecordedAndTheOthersAreStillPruned(): void
    {
        $broken = new MailboxSettings('No password', 'imap.example.test', 993, MailboxEncryption::SSL, 'a@example.test', 'INBOX', 'Processed', 30 * 1024 * 1024, true, 1, 1);
        $down = new MailboxSettings('Unreachable', 'imap2.example.test', 993, MailboxEncryption::SSL, 'b@example.test', 'INBOX', 'Processed', 30 * 1024 * 1024, true, 2, 2);
        $good = new MailboxSettings('Working', 'imap3.example.test', 993, MailboxEncryption::SSL, 'c@example.test', 'INBOX', 'Processed', 30 * 1024 * 1024, true, 3, 3);
        $this->mailboxes = [$good, $broken, $down];
        $this->mailbox = new RetentionMailbox(['Processed' => [150]]);
        $this->processed->add($good, 17, 150, new DateTimeImmutable('2026-08-01T00:00:00+00:00'));
        $failures = [];
        $job = new RetentionCleanupJob(
            $this->store(),
            $this->processed,
            new RetentionMailboxSettingsStore($this->mailboxes),
            static fn (): RetentionSettings => RetentionSettings::fromValues('0', '30', '1', '30'),
            static fn (MailboxSettings $mailbox): string => $mailbox->sourceId === 1 ? '' : 'password',
            function (MailboxSettings $mailbox): MailboxInterface {
                if ($mailbox->sourceId === 2) {
                    throw new RuntimeException('Connection refused.');
                }

                return $this->mailbox;
            },
            new RetentionTestClock(),
            25,
            static function (MailboxSettings $mailbox, string $message) use (&$failures): void {
                $failures[$mailbox->sourceId] = $message;
            }
        );

        $result = $job->processNext(null);
        while ($result !== null && ! $result->isComplete()) {
            $result = $job->processNext($result->checkpoint());
        }

        self::assertTrue($result?->isComplete());
        self::assertSame([150], $this->mailbox->deleted['Processed'], 'the working mailbox was pruned after the two that failed');
        self::assertSame([
            1 => 'Processed-folder cleanup failed: No mailbox password is configured.',
            2 => 'Processed-folder cleanup failed: Connection refused.',
        ], $failures);
    }

    public function testAFailingLastMailboxEndsThePhaseWithoutAnError(): void
    {
        $this->mailbox([150]);
        $job = new RetentionCleanupJob(
            $this->store(),
            $this->processed,
            new RetentionMailboxSettingsStore($this->mailboxes),
            static fn (): RetentionSettings => RetentionSettings::fromValues('0', '30', '1', '30'),
            static fn (MailboxSettings $mailbox): string => '',
            fn (): MailboxInterface => $this->mailbox,
            new RetentionTestClock()
        );

        self::assertTrue($job->processNext(null)?->isComplete(), 'recorded in the log, retried at the next daily run');
        self::assertSame([], $this->mailbox->deleted);
    }

    public function testADoneCheckpointCompletesAndTheNextDailyRunDoesTheWork(): void
    {
        $clock = new RetentionRunnerClock();
        $stateStore = new JobStateStore();
        $runner = new JobRunner(new JobLock(new_options_database()), $stateStore, $clock, 60, 10, 180);
        $stateStore->save('retention_cleanup', JobState::empty()->withCheckpoint('{"phase":"done"}', 0));
        $settings = $this->mailbox([150]);
        $this->processed->add($settings, 17, 150, new DateTimeImmutable('2026-08-01T00:00:00+00:00'));
        $job = $this->job(RetentionSettings::fromValues('0', '30', '1', '30'), 25, $clock);

        self::assertSame(JobRunStatus::COMPLETED, $runner->run($job)->status);
        self::assertNull($stateStore->load($job->id())->checkpoint);
        self::assertSame([], $this->mailbox->deleted);
        self::assertSame(JobRunStatus::NOT_DUE, $runner->run($job)->status);

        $clock->advanceDays(2);

        self::assertSame(JobRunStatus::COMPLETED, $runner->run($job)->status);
        self::assertSame([150], $this->mailbox->deleted['Processed']);
    }

    private function job(RetentionSettings $settings, int $batchSize = 25, ?ClockInterface $clock = null): RetentionCleanupJob
    {
        return new RetentionCleanupJob(
            $this->store(),
            $this->processed,
            new RetentionMailboxSettingsStore($this->mailboxes),
            static fn (): RetentionSettings => $settings,
            static fn (MailboxSettings $mailbox): string => 'password-' . $mailbox->id,
            fn (): MailboxInterface => $this->mailbox,
            $clock ?? new RetentionTestClock(),
            $batchSize
        );
    }

    private function store(): RetentionStore
    {
        return new RetentionStore($this->database, $this->storage);
    }

    /** @param list<int> $uids */
    private function mailbox(array $uids): MailboxSettings
    {
        $this->mailbox = new RetentionMailbox(['Processed' => $uids]);
        $settings = new MailboxSettings('Processed mailbox', 'imap.example.test', 993, MailboxEncryption::SSL, 'intake@example.test', 'INBOX', 'Processed', 30 * 1024 * 1024, true, 1, 1);
        $this->mailboxes = [$settings];

        return $settings;
    }

    private static function file(string $character, string $extension = 'eml'): string
    {
        return str_repeat($character, 64) . '.' . $extension;
    }
}

/**
 * The retention tables in memory. Each statement is matched on the SQL the store sends and evaluated against
 * its bound arguments, so the comparison operators in the store's SQL are what the rows are filtered by.
 * START TRANSACTION snapshots the rows and ROLLBACK restores them. failOn names statements (`|`-separated
 * substrings) that fail with a database error.
 */
final class RetentionTestDatabase extends DatabaseConnection
{
    /** @var array<int, array{status: string, raw_path: ?string, body_text: ?string, retention_until: string, received_at: string}> */
    public array $messages = [];
    /** @var array<int, array{message_id: int, storage_path: string, extracted_text: ?string}> */
    public array $attachments = [];
    /** @var array<int, list<string>> */
    public array $candidates = [];
    /** @var array<int, array{storage_path: string, created_at: string, status: string}> posters uploaded on My events */
    public array $uploads = [];
    /** @var array<int, string> id => expires_at */
    public array $tokens = [];
    /** @var array<int, string> id => created_at */
    public array $audit = [];
    /** @var list<string> */
    public array $statements = [];
    public ?string $failOn = null;

    /** @var array{0: string, 1: list<mixed>} */
    private array $prepared = ['', []];
    private ?array $snapshot = null;
    private string $lastError = '';

    public function message(int $id, string $status, string $retentionUntil = '2026-09-01 00:00:00', string $receivedAt = '2026-08-01 00:00:00'): void
    {
        $this->messages[$id] = [
            'status' => $status,
            'raw_path' => str_repeat((string) $id, 64) . '.eml',
            'body_text' => 'body ' . $id,
            'retention_until' => $retentionUntil,
            'received_at' => $receivedAt,
        ];
    }

    public function attachment(int $id, int $messageId, string $path): void
    {
        $this->attachments[$id] = ['message_id' => $messageId, 'storage_path' => $path, 'extracted_text' => 'text'];
    }

    /** @return list<int> The messages whose raw pointer has been cleared. */
    public function cleared(): array
    {
        return array_keys(array_filter($this->messages, static fn (array $m): bool => $m['raw_path'] === null));
    }

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        $this->prepared = [$query, $arguments];

        return $query;
    }

    public function query(string $query): int|false
    {
        $this->statements[] = $query;

        if ($this->fails($query)) {
            return false;
        }

        [, $arguments] = $this->prepared;

        switch (true) {
            case $query === 'START TRANSACTION':
                $this->snapshot = [$this->messages, $this->attachments];

                return 0;
            case $query === 'COMMIT':
                $this->snapshot = null;

                return 0;
            case $query === 'ROLLBACK':
                [$this->messages, $this->attachments] = $this->snapshot ?? [$this->messages, $this->attachments];
                $this->snapshot = null;

                return 0;
            case str_starts_with($query, 'UPDATE `wp_adct_pi_inbound_messages` SET raw_path = NULL, body_text = NULL'):
                [, $id] = $arguments;

                if (($this->messages[$id]['raw_path'] ?? null) === null) {
                    return 0;
                }

                $this->messages[$id]['raw_path'] = null;
                $this->messages[$id]['body_text'] = null;

                return 1;
            case str_starts_with($query, "UPDATE `wp_adct_pi_attachments` SET storage_path = '', extracted_text = NULL"):
                [, $messageId] = $arguments;
                $changed = 0;

                foreach ($this->attachments as $id => $row) {
                    if ($row['message_id'] === $messageId) {
                        $this->attachments[$id] = ['message_id' => $messageId, 'storage_path' => '', 'extracted_text' => null];
                        ++$changed;
                    }
                }

                return $changed;
            case str_starts_with($query, "UPDATE `wp_adct_pi_attachments` SET storage_path = '', updated_at = %s WHERE id = %d AND message_id = 0"):
                $this->uploads[$arguments[1]]['storage_path'] = '';

                return 1;
            case preg_match('/^DELETE FROM `wp_adct_pi_(action_tokens|audit_log)` WHERE id IN \(/', $query, $m) === 1:
                $table = $m[1] === 'action_tokens' ? 'tokens' : 'audit';
                $before = count($this->{$table});
                $this->{$table} = array_diff_key($this->{$table}, array_flip($arguments));

                return $before - count($this->{$table});
        }

        throw new RuntimeException('Unexpected statement: ' . $query);
    }

    public function getResults(string $query): array
    {
        $this->statements[] = $query;

        if ($this->fails($query)) {
            return [];
        }

        [, $arguments] = $this->prepared;

        if (preg_match('/^SELECT id FROM `wp_adct_pi_(action_tokens|audit_log)` WHERE (\w+) (<=?) %s AND id > %d ORDER BY id ASC LIMIT %d$/', $query, $m) === 1) {
            [$cutoff, $afterId, $limit] = $arguments;
            $rows = $m[1] === 'action_tokens' ? $this->tokens : $this->audit;
            $ids = array_keys(array_filter(
                $rows,
                static fn (string $at, int $id): bool => $id > $afterId && ($m[3] === '<' ? $at < $cutoff : $at <= $cutoff),
                ARRAY_FILTER_USE_BOTH
            ));

            return array_map(static fn (int $id): array => ['id' => $id], array_slice($ids, 0, $limit));
        }

        if (str_starts_with($query, 'SELECT m.id FROM `wp_adct_pi_inbound_messages` m WHERE')) {
            $limit = array_pop($arguments);
            $afterId = array_pop($arguments);
            $ids = array_filter(array_keys($this->messages), fn (int $id): bool => $id > $afterId && $this->expired($id, $arguments));

            return array_map(static fn (int $id): array => ['id' => $id], array_slice(array_values($ids), 0, $limit));
        }

        if (str_starts_with($query, 'SELECT m.raw_path FROM `wp_adct_pi_inbound_messages` m WHERE') && str_ends_with($query, 'FOR UPDATE')) {
            $id = array_pop($arguments);

            return $this->expired($id, $arguments) ? [['raw_path' => $this->messages[$id]['raw_path']]] : [];
        }

        if ($query === 'SELECT storage_path FROM `wp_adct_pi_attachments` WHERE message_id = %d ORDER BY id ASC FOR UPDATE') {
            return array_values(array_map(
                static fn (array $row): array => ['storage_path' => $row['storage_path']],
                array_filter($this->attachments, static fn (array $row): bool => $row['message_id'] === $arguments[0])
            ));
        }

        if (preg_match('/^SELECT a\.(id|storage_path) FROM `wp_adct_pi_attachments` a WHERE a\.message_id = 0/', $query, $m) === 1) {
            $last = array_pop($arguments);
            $cutoff = array_shift($arguments);
            $rows = array_filter($this->uploads, static fn (array $u): bool => $u['storage_path'] !== ''
                && $u['created_at'] <= $cutoff && ! in_array($u['status'], $arguments, true));

            return $m[1] === 'id'
                ? array_map(static fn (int $id): array => ['id' => $id], array_slice(array_keys($rows), 0, $last))
                : (isset($rows[$last]) ? [['storage_path' => $rows[$last]['storage_path']]] : []);
        }

        throw new RuntimeException('Unexpected select: ' . $query);
    }

    public function getRow(string $query): ?array
    {
        throw new RuntimeException('Retention does not read single rows.');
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
        return '';
    }

    public function clearLastError(): void
    {
        $this->lastError = '';
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    /**
     * @param list<mixed> $arguments floor, received cutoff, raw-path pattern, three statuses, five live candidate statuses,
     *        then 'duplicate'. A candidate listed as 'duplicate' is one the review queue shows; 'duplicate_unlisted' is
     *        an unchanged repeat nobody will decide (the store's JSON check), which never keeps files.
     */
    private function expired(int $id, array $arguments): bool
    {
        [$floor, $receivedCutoff, $pattern, $s1, $s2, $s3, $c1, $c2, $c3, $c4, $c5, $duplicate] = $arguments;
        $message = $this->messages[$id] ?? null;

        return $message !== null
            && $message['retention_until'] <= $floor
            && $message['received_at'] <= $receivedCutoff
            && $message['raw_path'] !== null
            && preg_match('/' . $pattern . '/', $message['raw_path']) === 1
            && in_array($message['status'], [$s1, $s2, $s3], true)
            && array_intersect($this->candidates[$id] ?? [], [$c1, $c2, $c3, $c4, $c5, $duplicate]) === [];
    }

    private function fails(string $query): bool
    {
        foreach ($this->failOn === null ? [] : explode('|', $this->failOn) as $needle) {
            if (str_starts_with($query, $needle)) {
                $this->lastError = 'Injected failure.';

                return true;
            }
        }

        return false;
    }
}

final class RetentionTestStorage extends PrivateStorage
{
    /** @var list<string> */
    public array $deleted = [];
    /** @var list<string> */
    public array $failing = [];

    public function storeRawMessage(string $rawMessage): string
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function storeAttachment(string $content, string $extension): string
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function readRawMessage(string $relativePath): string
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function resolveAttachmentPath(string $relativePath): string
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function delete(string $relativePath): void
    {
        if (in_array($relativePath, $this->failing, true)) {
            throw new RuntimeException('Disk refused.');
        }

        $this->deleted[] = $relativePath;
    }
}

final class RetentionProcessedMailboxMessageStore extends ProcessedMailboxMessageStore
{
    /**
     * @var list<array{
     *     source_id: int,
     *     identity: string,
     *     uid_validity: int,
     *     uid: int,
     *     internal_date: DateTimeImmutable
     * }>
     */
    public array $records = [];

    /** @var list<int> */
    public array $deletedUids = [];

    /** @var list<int> */
    public array $discardedUids = [];

    /**
     * @var list<array{source_id: int, uid_validity: int, cutoff: DateTimeImmutable, limit: int}>
     */
    public array $lookups = [];

    public function __construct()
    {
    }

    public function add(
        MailboxSettings $settings,
        int $uidValidity,
        int $uid,
        DateTimeImmutable $internalDate
    ): void {
        $this->records[] = [
            'source_id' => $settings->sourceId,
            'identity' => $settings->processedFolderIdentity(),
            'uid_validity' => $uidValidity,
            'uid' => $uid,
            'internal_date' => $internalDate,
        ];
    }

    public function recordMoved(
        MailboxSettings $settings,
        \ADCT\ParishIntake\Intake\Imap\MailboxMoveReceipt $receipt,
        DateTimeImmutable $internalDate,
        DateTimeImmutable $recordedAt
    ): void {
        $this->add($settings, $receipt->destinationUidValidity, $receipt->destinationUid, $internalDate);
    }

    public function findExpired(
        MailboxSettings $settings,
        int $uidValidity,
        DateTimeImmutable $cutoff,
        int $limit
    ): array {
        $this->lookups[] = [
            'source_id' => $settings->sourceId,
            'uid_validity' => $uidValidity,
            'cutoff' => $cutoff,
            'limit' => $limit,
        ];
        $uids = [];

        foreach ($this->records as $record) {
            if (
                $record['source_id'] === $settings->sourceId
                && $record['identity'] === $settings->processedFolderIdentity()
                && $record['uid_validity'] === $uidValidity
                && $record['internal_date'] <= $cutoff
            ) {
                $uids[] = $record['uid'];
            }
        }

        sort($uids, SORT_NUMERIC);

        return array_slice($uids, 0, $limit);
    }

    public function discardStale(MailboxSettings $settings, int $currentUidValidity): void
    {
        $identity = $settings->processedFolderIdentity();
        $staleUids = [];

        foreach ($this->records as $record) {
            if (
                $record['source_id'] === $settings->sourceId
                && (
                    $record['identity'] !== $identity
                    || $record['uid_validity'] !== $currentUidValidity
                )
            ) {
                $staleUids[] = $record['uid'];
            }
        }

        $this->discardedUids = array_merge($this->discardedUids, $staleUids);
        $this->records = array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['source_id'] !== $settings->sourceId
                || (
                    $record['identity'] === $identity
                    && $record['uid_validity'] === $currentUidValidity
                )
        ));
    }

    public function deleteOwned(
        MailboxSettings $settings,
        int $uidValidity,
        int $uid
    ): void {
        $this->deletedUids[] = $uid;
        $identity = $settings->processedFolderIdentity();
        $this->records = array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['source_id'] !== $settings->sourceId
                || $record['identity'] !== $identity
                || $record['uid_validity'] !== $uidValidity
                || $record['uid'] !== $uid
        ));
    }
}

final class RetentionMailboxSettingsStore extends MailboxRepository
{
    /**
     * @param list<MailboxSettings> $mailboxes
     */
    public function __construct(private array $mailboxes)
    {
    }

    public function findActiveMailboxes(): array
    {
        return $this->mailboxes;
    }
}

final class RetentionMailbox implements MailboxInterface
{
    /**
     * @param array<string, list<int>> $uidsByFolder
     */
    public function __construct(
        public array $uidsByFolder
    ) {
    }

    /** @var list<array{criteria: MailboxSearchCriteria, folder: string}> */
    public array $searchCriteria = [];

    /** @var array<string, list<int>> */
    public array $deleted = [];

    /** @var array<string, int> */
    public array $uidValidityByFolder = [];

    public bool $closed = false;

    public function listFolders(): array
    {
        return array_keys($this->uidsByFolder);
    }

    public function ensureFolder(string $folder): void
    {
        $this->uidsByFolder[$folder] ??= [];
    }

    public function uidValidity(?string $folder = null): int
    {
        $folder = $folder ?? 'INBOX';

        return $this->uidValidityByFolder[$folder] ?? 17;
    }

    public function uidNext(string $folder): int
    {
        $uids = $this->uidsByFolder[$folder] ?? [];

        return $uids === [] ? 1 : max($uids) + 1;
    }

    public function search(MailboxSearchCriteria $criteria): array
    {
        return $this->searchFolder($criteria, $criteria->folder ?? 'INBOX');
    }

    public function searchFolder(MailboxSearchCriteria $criteria, string $folder): array
    {
        $this->searchCriteria[] = ['criteria' => $criteria, 'folder' => $folder];
        $uids = $this->uidsByFolder[$folder] ?? [];

        if ($criteria->afterUid !== null) {
            $uids = array_values(array_filter(
                $uids,
                static fn (int $uid): bool => $uid > $criteria->afterUid
            ));
        }

        if ($criteria->beforeUid !== null) {
            $uids = array_values(array_filter(
                $uids,
                static fn (int $uid): bool => $uid <= $criteria->beforeUid
            ));
        }

        sort($uids, SORT_NUMERIC);

        return $uids;
    }

    public function fetch(int $uid): \ADCT\ParishIntake\Intake\Imap\RawMailMessage
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function move(int $uid, string $folder): void
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function moveWithReceipt(int $uid, string $folder): ?MailboxMoveReceipt
    {
        throw new RuntimeException('Not used in retention tests.');
    }

    public function delete(int $uid, string $folder): void
    {
        $this->deleted[$folder] ??= [];
        $this->deleted[$folder][] = $uid;
        $uids = $this->uidsByFolder[$folder] ?? [];
        $this->uidsByFolder[$folder] = array_values(array_filter(
            $uids,
            static fn (int $existingUid): bool => $existingUid !== $uid
        ));
    }

    public function markSeen(int $uid): void
    {
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

final class RetentionTestClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-25T01:00:00+02:00', new DateTimeZone('Africa/Johannesburg'));
    }
}

final class RetentionRunnerClock implements ClockInterface
{
    private DateTimeImmutable $instant;

    public function __construct()
    {
        $this->instant = new DateTimeImmutable('2026-09-25T02:00:00+02:00', new DateTimeZone('Africa/Johannesburg'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }

    public function advanceDays(int $days): void
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('The test clock can only advance by whole days.');
        }

        $this->instant = $this->instant->add(new \DateInterval('P' . $days . 'D'));
    }
}
