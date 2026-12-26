<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\Imap\ConnectionFailed;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\Imap\MailboxMoveReceipt;
use ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria;
use ADCT\ParishIntake\Intake\Imap\MessageTooLarge;
use ADCT\ParishIntake\Intake\Imap\ProtocolError;
use ADCT\ParishIntake\Intake\Imap\RawMailMessage;
use ADCT\ParishIntake\Intake\InboundMessageRecord;
use ADCT\ParishIntake\Intake\InboundMessageStore;
use ADCT\ParishIntake\Intake\InboundMessageStoreResult;
use ADCT\ParishIntake\Intake\MailboxCheckpoint;
use ADCT\ParishIntake\Intake\MailboxCheckReport;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\ProcessedMailboxMessageStore;
use ADCT\ParishIntake\Intake\SourceHealthRecorder;
use ADCT\ParishIntake\Intake\SourceHealthState;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailboxPollingJobTest extends TestCase
{
    public const SOURCE_ID = 17;

    public function testResendsWithDifferentMessageIdsAreDeduplicatedByNormalisedContent(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('first@example.test', "Same  event\r\nnotice.");
        $server->inbox[2] = $this->rawMessage('second@example.test', "Same event\nnotice.");
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(2, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([], $server->inbox);
        self::assertSame([1, 2], $server->movedTo['Processed']);
        self::assertSame([1001, 1002], array_column($fixture['processedMessages']->records, 'uid'));
    }

    public function testASignatureLogoIsKeptButMarkedAndComesAfterTheAttachedPoster(): void
    {
        $png = static function (int $width, int $height): string {
            $header = 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";

            return base64_encode("\x89PNG\r\n\x1A\n" . pack('N', 13) . $header . pack('N', crc32($header)));
        };
        $server = new PollingMailboxServer();
        $server->inbox[1] = implode("\r\n", [
            'From: Example Notices <notices@example.test>', 'Message-ID: <logo@example.test>', 'Subject: Example event notice',
            'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="example"', '',
            '--example', 'Content-Type: text/plain', '', 'Poster attached.',
            '--example', 'Content-Type: image/png; name="crest.png"', 'Content-Disposition: inline; filename="crest.png"',
            'Content-Transfer-Encoding: base64', '', $png(240, 120),
            '--example', 'Content-Type: image/png; name="poster.png"', 'Content-Disposition: attachment; filename="poster.png"',
            'Content-Transfer-Encoding: base64', '', $png(800, 1200),
            '--example--', '',
        ]);
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        $attachments = $fixture['messages']->records[0]->attachments;
        self::assertSame(['poster.png' => 'pending', 'crest.png' => 'likely_logo'], array_column($attachments, 'status', 'filename'));
        self::assertSame(
            base64_decode($png(240, 120), true),
            $fixture['storage']->files[$attachments[1]->storagePath] ?? null,
            'Staff can still open a picture that was wrongly taken for a logo.'
        );
    }

    public function testTheSameBodyUnderANewSubjectIsStoredAsAnotherMessage(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('first@example.test', 'Please see attached.', subject: 'Parish fete 12 May');
        $server->inbox[2] = $this->rawMessage('second@example.test', 'Please see attached.', subject: 'Fete POSTPONED to 19 May');
        // The same email delivered again, with its subject re-spaced, is still a duplicate.
        $server->inbox[3] = $this->rawMessage('second@example.test', 'Please see attached.', subject: 'Fete  postponed to 19 May');
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame(
            ['Parish fete 12 May', 'Fete POSTPONED to 19 May'],
            array_map(static fn (InboundMessageRecord $record): string => $record->subject, $fixture['messages']->records)
        );
        self::assertSame([1, 2, 3], $server->movedTo['Processed']);
    }

    public function testSuccessfulMoveWithoutCopyUidIsNotRecordedAsOwned(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('without-copyuid@example.test', 'No exact destination UID mapping.');
        $server->includeCopyUidReceipt = false;
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertSame([], $fixture['processedMessages']->records);
        self::assertSame([1], $server->movedTo['Processed']);
    }

    public function testMailboxWithoutAPreviousCheckIsDueImmediately(): void
    {
        $server = new PollingMailboxServer();
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertSame(1, $server->connectionCount);
        self::assertSame('2026-09-25 03:00:00', $fixture['health']->state?->lastCheckedAt);
        self::assertTrue($fixture['checkpoints']->checkpoints[self::SOURCE_ID]->scanComplete);
    }

    public function testMailboxIsNotPolledBeforeItsConfiguredIntervalHasElapsed(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('not-due@example.test', 'Wait for the configured interval.');
        $settings = $this->settings(
            pollIntervalMinutes: 10,
            lastCheckedAt: '2026-09-25 02:55:00'
        );
        $fixture = $this->fixture($server, settings: $settings);

        $this->finish($fixture['job']);

        self::assertSame(0, $server->connectionCount);
        self::assertArrayHasKey(1, $server->inbox);
        self::assertSame([], $fixture['messages']->records);
        self::assertSame([], $fixture['checkpoints']->checkpoints);
    }

    public function testMailboxIsPolledWhenItsConfiguredIntervalHasElapsed(): void
    {
        $server = new PollingMailboxServer();
        $settings = $this->settings(
            pollIntervalMinutes: 10,
            lastCheckedAt: '2026-09-25 02:50:00'
        );
        $fixture = $this->fixture($server, settings: $settings);

        $this->finish($fixture['job']);

        self::assertSame(1, $server->connectionCount);
        self::assertSame('2026-09-25 03:00:00', $fixture['health']->state?->lastCheckedAt);
        self::assertTrue($fixture['checkpoints']->checkpoints[self::SOURCE_ID]->scanComplete);
    }

    public function testDueMailboxIsNotStarvedByAnEarlierNotDueSource(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('due@example.test', 'Process this due mailbox.');
        $settingsList = [
            $this->settings(
                pollIntervalMinutes: 10,
                lastCheckedAt: '2026-09-25 02:55:00',
                sourceId: 16
            ),
            $this->settings(),
        ];
        $fixture = $this->fixture($server, settingsList: $settingsList);

        $this->finish($fixture['job']);

        self::assertSame(0, $server->connectionsBySource[16] ?? 0);
        self::assertGreaterThan(0, $server->connectionsBySource[self::SOURCE_ID] ?? 0);
        self::assertSame([1], $server->movedTo['Processed']);
        self::assertArrayNotHasKey(16, $fixture['checkpoints']->checkpoints);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
    }

    public function testIncompleteScanResumesImmediatelyDespiteARecentSuccessfulCheck(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('resume-first@example.test', 'Resume the first notice.');
        $server->inbox[2] = $this->rawMessage('resume-second@example.test', 'Resume the second notice.');
        $settings = $this->settings(lastCheckedAt: '2026-09-25 02:59:00');
        $fixture = $this->fixture($server, settings: $settings);
        $fixture['checkpoints']->checkpoints[self::SOURCE_ID] = new MailboxCheckpoint(12345, 0);

        $this->finish($fixture['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame(2, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertTrue($fixture['checkpoints']->checkpoints[self::SOURCE_ID]->scanComplete);
    }

    /** #264: a mailbox saved on the Mailboxes screen starts at this interval, not the daily default of other sources. */
    public function testANewMailboxIsDueAgainTenMinutesAfterASuccessfulCheck(): void
    {
        self::assertSame(MailboxPollingJob::DEFAULT_INTERVAL_SECONDS, MailboxSettings::NEW_MAILBOX_POLL_INTERVAL_MINUTES * 60);

        foreach (['2026-09-25 02:50:01' => 0, '2026-09-25 02:50:00' => 1] as $lastCheckedAt => $connections) {
            $server = new PollingMailboxServer();
            $fixture = $this->fixture($server, settings: $this->settings(
                pollIntervalMinutes: MailboxSettings::NEW_MAILBOX_POLL_INTERVAL_MINUTES,
                lastCheckedAt: $lastCheckedAt
            ));
            $this->finish($fixture['job']);

            self::assertSame($connections, $server->connectionCount, $lastCheckedAt);
        }
    }

    /** #266 */
    public function testAManualRunChecksAMailboxBeforeItsIntervalAndCronStillWaits(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('manual@example.test', 'Checked by hand.');
        $fixture = $this->fixture($server, settings: $this->settings(lastCheckedAt: '2026-09-25 02:59:00'));

        $fixture['job']->beginRun();
        $this->finish($fixture['job']);
        self::assertSame(0, $server->connectionCount);

        $fixture['job']->beginManualRun();
        $this->finish($fixture['job']);
        self::assertSame([1], $server->movedTo['Processed']);
        self::assertEquals(new MailboxCheckReport(1), $fixture['job']->report());

        $connections = $server->connectionCount;
        $fixture['job']->beginRun();
        $this->finish($fixture['job']);
        self::assertSame($connections, $server->connectionCount, 'The manual permission must not leak into the next run.');
    }

    /** #266: a wait after a failure protects the mail server, so a person does not skip it either. */
    public function testAManualRunKeepsTheRetryWaitAndReportsIt(): void
    {
        $server = new PollingMailboxServer();
        $fixture = $this->fixture($server, settings: $this->settings(lastCheckedAt: '2026-09-25 02:55:00', consecutiveFailures: 1));

        $fixture['job']->beginManualRun();
        $this->finish($fixture['job']);

        self::assertSame(0, $server->connectionCount);
        self::assertEquals(new MailboxCheckReport(0, waitingToRetry: 1), $fixture['job']->report());
    }

    public function testTheReportSeparatesFailedUnreachedAndSwitchedOffMailboxes(): void
    {
        $server = new PollingMailboxServer();
        $server->failNextSearch = true;
        $fixture = $this->fixture($server, settingsList: [$this->settings(sourceId: 16), $this->settings(), $this->settings(sourceId: 18)]);
        $fixture['checkpoints']->switchedOff = 2;
        $fixture['health']->known = [16, self::SOURCE_ID, 18];
        $job = $fixture['job'];

        $job->beginManualRun();
        self::assertNull($job->report(), 'A run that never listed the mailboxes has nothing to say.');
        $first = $job->processNext(null);
        self::assertEquals(new MailboxCheckReport(0, failed: 1, notReached: 2, switchedOff: 2), $job->report());
        $this->finish($job, $first?->checkpoint());
        self::assertEquals(new MailboxCheckReport(2, failed: 1, switchedOff: 2), $job->report());

        $fixture['checkpoints']->mailboxes = [];
        $job->beginManualRun();
        $this->finish($job);
        self::assertEquals(new MailboxCheckReport(0, switchedOff: 2), $job->report());
    }

    public function testFailedPollUsesShortRetryBackoffInsteadOfTheSourceInterval(): void
    {
        $server = new PollingMailboxServer();
        $server->failNextSearch = true;
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertSame(1, $server->connectionCount);
        self::assertSame(1, $server->searchCount);
        self::assertSame(1, $fixture['health']->state?->consecutiveFailures);
        self::assertSame('2026-09-25 03:00:00', $fixture['health']->state?->lastCheckedAt);

        $beforeBackoff = $this->settings(
            pollIntervalMinutes: Source::DEFAULT_POLL_INTERVAL_MINUTES,
            lastCheckedAt: '2026-09-25 02:55:00',
            consecutiveFailures: 1
        );
        $deferred = $this->fixture($server, $fixture['messages'], $fixture['checkpoints'], $fixture['health'], $beforeBackoff);
        $this->finish($deferred['job']);

        self::assertSame(1, $server->connectionCount);
        self::assertSame(1, $server->searchCount);

        $afterBackoff = $this->settings(
            pollIntervalMinutes: Source::DEFAULT_POLL_INTERVAL_MINUTES,
            lastCheckedAt: '2026-09-25 02:50:00',
            consecutiveFailures: 1
        );
        $retried = $this->fixture($server, $fixture['messages'], $fixture['checkpoints'], $fixture['health'], $afterBackoff);
        $this->finish($retried['job']);

        self::assertSame(2, $server->connectionCount);
        self::assertSame(2, $server->searchCount);
        self::assertTrue($fixture['checkpoints']->checkpoints[self::SOURCE_ID]->scanComplete);
        self::assertSame(0, $fixture['health']->state?->consecutiveFailures);
    }

    public function testRetryBackoffDoublesAndCapsAtSixHours(): void
    {
        foreach ([
            [2, '2026-09-25 02:41:00', 0],
            [2, '2026-09-25 02:40:00', 1],
            [7, '2026-09-24 21:01:00', 0],
            [7, '2026-09-24 21:00:00', 1],
        ] as [$failures, $lastCheckedAt, $expectedConnections]) {
            $server = new PollingMailboxServer();
            $settings = $this->settings(
                pollIntervalMinutes: Source::DEFAULT_POLL_INTERVAL_MINUTES,
                lastCheckedAt: $lastCheckedAt,
                consecutiveFailures: $failures
            );
            $fixture = $this->fixture($server, settings: $settings);

            $this->finish($fixture['job']);

            self::assertSame(
                $expectedConnections,
                $server->connectionCount,
                'Unexpected retry eligibility after ' . $failures . ' failures.'
            );
        }
    }

    public function testInterruptedRunResumesFromTheDurableMailboxCheckpoint(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('first@example.test', 'First event.');
        $server->inbox[2] = $this->rawMessage('second@example.test', 'Second event.');
        $fixture = $this->fixture($server);

        $firstStep = $fixture['job']->processNext(null);

        self::assertInstanceOf(JobStepResult::class, $firstStep);
        self::assertFalse($firstStep->isComplete());
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);

        $resumed = $this->fixture(
            $server,
            $fixture['messages'],
            $fixture['checkpoints'],
            $fixture['health'],
            $this->settings(lastCheckedAt: '2026-09-25 03:00:00')
        );
        $this->finish($resumed['job'], $firstStep->checkpoint());

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame(2, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([], $server->inbox);
    }

    public function testUidValidityChangeRescansAndDeduplicatesAlreadyStoredMail(): void
    {
        $server = new PollingMailboxServer();
        $server->uidValidity = 54321;
        $raw = $this->rawMessage('already-stored@example.test', 'Already stored.');
        $server->inbox[4] = $raw;
        $fixture = $this->fixture($server);
        $record = new InboundMessageRecord(
            self::SOURCE_ID,
            '<already-stored@example.test>',
            (new MessageContentHasher())->hash('Already stored.', [], 'notices@example.test', 'Example event notice'),
            'notices@example.test',
            'Example Notices',
            'Example notice',
            new DateTimeImmutable('2026-09-25T04:00:00+00:00'),
            'existing.eml'
        );
        $fixture['messages']->store($record, '2026-09-25 04:00:00');
        $fixture['checkpoints']->checkpoints[self::SOURCE_ID] = new MailboxCheckpoint(12345, 99);

        $this->finish($fixture['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(54321, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->uidValidity);
        self::assertSame(4, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([4], $server->movedTo['Processed']);
    }

    public function testOversizedMessageIsSkippedAndMovedAsideWithoutBlockingLaterMail(): void
    {
        $server = new PollingMailboxServer();
        $settings = $this->settings(maxMessageSizeBytes: 512);
        $server->inbox[1] = $this->rawMessage(
            'large@example.test',
            str_repeat('oversized text ', 100)
        );
        $server->inbox[2] = $this->rawMessage('valid@example.test', 'A valid notice.');
        $fixture = $this->fixture($server, settings: $settings);

        $this->finish($fixture['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame(InboundMessageRecord::STATUS_SKIPPED, $fixture['messages']->records[0]->status);
        self::assertSame(InboundMessageRecord::STATUS_RECEIVED, $fixture['messages']->records[1]->status);
        self::assertSame([1], $server->movedTo[MailboxPollingJob::TOO_LARGE_FOLDER]);
        self::assertSame([2], $server->movedTo['Processed']);
        self::assertSame(2, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
    }

    public function testOversizedMessageUsesFreshConnectionWhenUidValidityMatches(): void
    {
        $server = new PollingMailboxServer();
        $server->oversizedFetchConnectionUsable = false;
        $settings = $this->settings(maxMessageSizeBytes: 512);
        $server->inbox[1] = $this->rawMessage('large@example.test', str_repeat('oversized text ', 100));
        $fixture = $this->fixture($server, settings: $settings);

        $this->finish($fixture['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(InboundMessageRecord::STATUS_SKIPPED, $fixture['messages']->records[0]->status);
        self::assertSame([1], $server->movedTo[MailboxPollingJob::TOO_LARGE_FOLDER]);
        self::assertSame(12345, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->uidValidity);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
    }

    public function testOversizedMessageWaitsForNextRunWhenFreshUidValidityChanges(): void
    {
        $server = new PollingMailboxServer();
        $server->oversizedFetchConnectionUsable = false;
        $server->uidValidityAfterOversizedFetch = 54321;
        $settings = $this->settings(maxMessageSizeBytes: 512);
        $server->inbox[1] = $this->rawMessage('large@example.test', str_repeat('oversized text ', 100));
        $fixture = $this->fixture($server, settings: $settings);

        $this->finish($fixture['job']);

        self::assertSame([], $server->movedTo[MailboxPollingJob::TOO_LARGE_FOLDER] ?? []);
        self::assertArrayHasKey(1, $server->inbox);
        self::assertSame(12345, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->uidValidity);
        self::assertSame(0, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);

        $server->inbox[1] = $this->rawMessage('replacement@example.test', 'A message in the replacement mailbox.');
        $resumed = $this->fixture(
            $server,
            $fixture['messages'],
            $fixture['checkpoints'],
            $fixture['health'],
            $this->settings(
                maxMessageSizeBytes: 512,
                lastCheckedAt: '2026-09-25 02:50:00',
                consecutiveFailures: 1
            )
        );
        $this->finish($resumed['job']);

        self::assertSame([1], $server->movedTo['Processed']);
        self::assertSame(54321, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->uidValidity);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
    }

    public function testAStorageFailureCountsAgainstTheMailboxButDoesNotBlockLaterMail(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('retry@example.test', 'Retry this notice.');
        $server->inbox[2] = $this->rawMessage('later@example.test', 'Store this other notice.');
        $fixture = $this->fixture($server);
        $fixture['storage']->failNextRawWrite = true;

        $this->finish($fixture['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(0, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertArrayHasKey(1, $server->inbox);
        self::assertSame([2], $server->movedTo['Processed']);
        self::assertSame(1, $fixture['health']->state?->consecutiveFailures);
        // Not the message's fault, so it uses up none of its attempts.
        self::assertSame(0, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->failedAttempts(1));

        $resumed = $this->fixture(
            $server,
            $fixture['messages'],
            $fixture['checkpoints'],
            $fixture['health'],
            $this->settings(lastCheckedAt: '2026-09-25 02:50:00')
        );
        $this->finish($resumed['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([], $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->messageFailures);
        self::assertSame([], $server->inbox);
        self::assertSame(0, $fixture['health']->state?->consecutiveFailures);
    }

    /** @return array<string, array{string}> */
    public static function sourceFaults(): array
    {
        return [
            'raw file write' => ['storage'],
            'message insert' => ['store'],
            'move to Processed' => ['move'],
            'connection dropped during the move' => ['move-connection'],
        ];
    }

    #[DataProvider('sourceFaults')]
    public function testStorageDatabaseAndFolderFailuresCountAgainstTheMailboxAndNeverQuarantine(string $fault): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('readable@example.test', 'A readable notice.');
        $messages = new PollingMessageStore();
        $checkpoints = new PollingCheckpointStore();
        $health = new PollingHealthStore();

        for ($run = 1; $run <= SourceHealthRecorder::UNRELIABLE_FAILURE_THRESHOLD; ++$run) {
            $fixture = $this->fixture($server, $messages, $checkpoints, $health);
            match ($fault) {
                'storage' => $fixture['storage']->failRawWrites = true,
                'store' => $messages->failStores = true,
                'move' => $server->moveFailure = new RuntimeException('NO [OVERQUOTA]'),
                'move-connection' => $server->moveFailure = new ConnectionFailed(),
            };

            $this->finish($fixture['job']);

            self::assertSame($run, $health->state?->consecutiveFailures);
            self::assertStringContainsString('UID 1 failed', (string) $health->state?->lastError);
            self::assertSame(0, $checkpoints->checkpoints[self::SOURCE_ID]->failedAttempts(1));
        }

        self::assertArrayHasKey(1, $server->inbox);
        self::assertArrayNotHasKey(MailboxPollingJob::FAILED_FOLDER, $server->movedTo);
        self::assertSame(SourceStatus::UNRELIABLE, $health->state?->status);

        foreach ($messages->records as $record) {
            self::assertNotSame('Unreadable message', $record->subject);
        }
    }

    public function testAnUnreadableMessageKeepsTheMailboxFailureStreak(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('poison@example.test', 'Fails on every read.');
        $server->failingFetchUids[1] = new ProtocolError();
        $fixture = $this->fixture($server, settings: $this->settings(lastCheckedAt: '2026-09-25 01:00:00', consecutiveFailures: 2));
        $fixture['health']->state = new SourceHealthState(SourceStatus::ACTIVE, null, null, null, 2, 'Mailbox poll failed.');

        // One step: the message alone. A later idle check that connects and searches may clear the streak.
        $fixture['job']->processNext(null);

        self::assertSame(2, $fixture['health']->state->consecutiveFailures);
        self::assertSame('Mailbox poll failed.', $fixture['health']->state->lastError);
        self::assertNotNull($fixture['health']->state->lastCheckedAt);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->failedAttempts(1));
        self::assertSame('ProtocolError', $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastFailure(1));
    }

    public function testAMessageThatFailsEveryReadIsMovedToFailedWithoutMarkingTheMailboxUnreliable(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('poison@example.test', 'Fails on every read.');
        $server->failingFetchUids[1] = true;
        $fixture = $this->fixture($server);

        for ($run = 1; $run <= MailboxPollingJob::MAX_MESSAGE_ATTEMPTS; ++$run) {
            $server->inbox[$run + 1] = $this->rawMessage('good-' . $run . '@example.test', 'Good notice ' . $run . '.');
            $this->finish($this->fixture(
                $server,
                $fixture['messages'],
                $fixture['checkpoints'],
                $fixture['health']
            )['job']);

            self::assertArrayHasKey(1, $server->inbox);
            self::assertSame($run, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->failedAttempts(1));
            self::assertSame(0, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
            self::assertSame(SourceStatus::ACTIVE, $fixture['health']->state?->status);
            self::assertSame(0, $fixture['health']->state?->consecutiveFailures);
        }

        self::assertSame([2, 3, 4], $server->movedTo['Processed']);
        $fetchesBefore = $server->fetchCount;

        $this->finish($this->fixture($server, $fixture['messages'], $fixture['checkpoints'], $fixture['health'])['job']);

        self::assertSame($fetchesBefore, $server->fetchCount, 'A quarantined message is moved without another read.');
        self::assertSame([1], $server->movedTo[MailboxPollingJob::FAILED_FOLDER]);
        self::assertContains(MailboxPollingJob::FAILED_FOLDER, $server->folders);
        self::assertSame([], $server->inbox);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([], $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->messageFailures);
        $recorded = end($fixture['messages']->records);
        self::assertNotFalse($recorded);
        self::assertSame('imap:12345:1', $recorded->externalId);
        self::assertSame(InboundMessageRecord::STATUS_SKIPPED, $recorded->status);
        self::assertSame(
            'Message could not be read after 3 attempts (last failure: RuntimeException). It was moved to the Failed folder.',
            $recorded->error
        );
        self::assertSame(SourceStatus::ACTIVE, $fixture['health']->state?->status);
    }

    public function testTheAttemptIsSavedBeforeTheMessageIsReadSoAFatalErrorStillCounts(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('fatal@example.test', 'Would exhaust memory.');
        $fixture = $this->fixture($server);
        $seen = null;
        $server->beforeFetch = static function () use ($fixture, &$seen): void {
            $seen = $fixture['checkpoints']->checkpoints[MailboxPollingJobTest::SOURCE_ID];
        };

        $this->finish($fixture['job']);

        self::assertInstanceOf(MailboxCheckpoint::class, $seen);
        self::assertSame(1, $seen->failedAttempts(1));
        self::assertSame('Processing stopped before it finished', $seen->lastFailure(1));
        self::assertSame([], $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->messageFailures);
    }

    public function testAConnectionFailureDuringAMessageCountsAgainstTheMailboxAndEndsItsRun(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('drop@example.test', 'The connection drops here.');
        $server->inbox[2] = $this->rawMessage('later@example.test', 'Not reached in this run.');
        $server->failingFetchUids[1] = new ConnectionFailed();
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertSame(1, $fixture['health']->state?->consecutiveFailures);
        self::assertSame(1, $server->fetchCount);
        self::assertSame([], $fixture['messages']->records);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->failedAttempts(1));
        self::assertSame('ConnectionFailed', $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastFailure(1));
    }

    public function testTheSameContentFromAnotherSenderIsStoredNotDropped(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('first@example.test', 'The deanery circular.');
        $server->inbox[2] = $this->rawMessage('second@example.test', 'The deanery circular.', 'other-parish@example.test');
        $server->inbox[3] = $this->rawMessage('resend@example.test', "The deanery\n circular.", 'OTHER-parish@example.test');
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame('notices@example.test', $fixture['messages']->records[0]->senderEmail);
        self::assertSame('other-parish@example.test', $fixture['messages']->records[1]->senderEmail);
        self::assertSame([1, 2, 3], $server->movedTo['Processed']);
    }

    public function testAReusedMessageIdWithDifferentContentIsStoredAsANewMessage(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('reused@example.test', 'The first notice.');
        $server->inbox[2] = $this->rawMessage('reused@example.test', 'A different notice.');
        $server->inbox[3] = $this->rawMessage('reused@example.test', "The first\n notice.");
        $fixture = $this->fixture($server);

        $this->finish($fixture['job']);

        self::assertCount(2, $fixture['messages']->records);
        self::assertSame('<reused@example.test>', $fixture['messages']->records[0]->externalId);
        self::assertSame(
            '<reused@example.test>#' . substr((string) $fixture['messages']->records[1]->contentHash, 0, 16),
            $fixture['messages']->records[1]->externalId
        );
        self::assertSame([1, 2, 3], $server->movedTo['Processed']);
    }

    public function testStoredMessageIsNotDuplicatedWhenItsMoveMustBeRetried(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('move-retry@example.test', 'Move after durable storage.');
        $fixture = $this->fixture($server);
        $server->failNextMove = true;

        $this->finish($fixture['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(0, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertArrayHasKey(1, $server->inbox);

        $resumed = $this->fixture(
            $server,
            $fixture['messages'],
            $fixture['checkpoints'],
            $fixture['health'],
            $this->settings(lastCheckedAt: '2026-09-25 02:50:00', consecutiveFailures: 1)
        );
        $this->finish($resumed['job']);

        self::assertCount(1, $fixture['messages']->records);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
        self::assertSame([1], $server->movedTo['Processed']);
    }

    public function testUniqueKeyRaceCleanupKeepsPreviouslyCommittedFiles(): void
    {
        $server = new PollingMailboxServer();
        $server->inbox[1] = $this->rawMessage('race@example.test', 'Store this once.');
        $fixture = $this->fixture($server);
        $fixture['storage']->files['committed.eml'] = 'Previously committed message.';
        $fixture['messages']->uniqueKeyRaceId = 99;

        $this->finish($fixture['job']);

        self::assertSame(
            ['committed.eml' => 'Previously committed message.'],
            $fixture['storage']->files
        );
        self::assertSame([1], $server->movedTo['Processed']);
        self::assertSame(1, $fixture['checkpoints']->checkpoints[self::SOURCE_ID]->lastUid);
    }

    /**
     * @param list<MailboxSettings>|null $settingsList
     * @return array{
     *     job: MailboxPollingJob,
     *     messages: PollingMessageStore,
     *     checkpoints: PollingCheckpointStore,
     *     processedMessages: PollingProcessedMailboxMessageStore,
     *     storage: PollingFileStorage,
     *     health: PollingHealthStore
     * }
     */
    private function fixture(
        PollingMailboxServer $server,
        ?PollingMessageStore $messages = null,
        ?PollingCheckpointStore $checkpoints = null,
        ?PollingHealthStore $health = null,
        ?MailboxSettings $settings = null,
        ?array $settingsList = null
    ): array {
        $messages ??= new PollingMessageStore();
        $checkpoints ??= new PollingCheckpointStore();
        $processedMessages = new PollingProcessedMailboxMessageStore();
        $storage = new PollingFileStorage();
        $health ??= new PollingHealthStore();
        $clock = new PollingClock();
        $checkpoints->mailboxes = $settingsList ?? [$settings ?? $this->settings()];
        $job = new MailboxPollingJob(
            $checkpoints,
            $messages,
            $processedMessages,
            $storage,
            new SourceHealthRecorder($health, $clock),
            new RawMessageInspector(),
            new AttachmentStoragePolicy(),
            new MessageContentHasher(),
            $clock,
            static fn (MailboxSettings $mailboxSettings): string => 'greenmail-test-password',
            static function (MailboxSettings $mailboxSettings, string $password) use ($server): MailboxInterface {
                ++$server->connectionCount;
                $server->connectionsBySource[$mailboxSettings->sourceId] =
                    ($server->connectionsBySource[$mailboxSettings->sourceId] ?? 0) + 1;

                return new PollingMailbox($server, $mailboxSettings->maxMessageSizeBytes);
            }
        );

        return [
            'job' => $job,
            'messages' => $messages,
            'checkpoints' => $checkpoints,
            'processedMessages' => $processedMessages,
            'storage' => $storage,
            'health' => $health,
        ];
    }

    private function settings(
        int $maxMessageSizeBytes = 30 * 1024 * 1024,
        int $pollIntervalMinutes = Source::DEFAULT_POLL_INTERVAL_MINUTES,
        ?string $lastCheckedAt = null,
        int $consecutiveFailures = 0,
        int $sourceId = self::SOURCE_ID
    ): MailboxSettings {
        return new MailboxSettings(
            'Invented test mailbox',
            'imap.example.test',
            993,
            MailboxEncryption::SSL,
            'intake@example.test',
            'INBOX',
            'Processed',
            $maxMessageSizeBytes,
            true,
            1,
            $sourceId,
            $pollIntervalMinutes,
            $lastCheckedAt,
            $consecutiveFailures
        );
    }

    private function rawMessage(string $messageId, string $body, string $from = 'notices@example.test', string $subject = 'Example event notice'): string
    {
        return implode("\r\n", [
            'From: Example Notices <' . $from . '>',
            'To: intake@example.test',
            'Date: Fri, 25 Sep 2026 04:00:00 +0000',
            'Message-ID: <' . $messageId . '>',
            'Subject: ' . $subject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            $body,
            '',
        ]);
    }

    private function finish(MailboxPollingJob $job, ?string $checkpoint = null): void
    {
        for ($stepCount = 0; $stepCount < 100; ++$stepCount) {
            $step = $job->processNext($checkpoint);

            if ($step === null) {
                return;
            }

            $checkpoint = $step->checkpoint();

            if ($step->isComplete()) {
                return;
            }
        }

        self::fail('The mailbox polling job did not complete its bounded test batch.');
    }
}

final class PollingMailboxServer
{
    public int $uidValidity = 12345;
    public int $processedUidValidity = 23456;
    public int $nextProcessedUid = 1000;
    public bool $includeCopyUidReceipt = true;
    public ?int $uidValidityAfterOversizedFetch = null;
    public int $connectionCount = 0;
    public int $searchCount = 0;
    /** @var array<int, int> */
    public array $connectionsBySource = [];
    public array $inbox = [];
    public array $folders = ['INBOX'];
    public array $movedTo = [];
    public bool $failNextMove = false;
    /** Every move throws this while set. */
    public ?\Throwable $moveFailure = null;
    public bool $oversizedFetchConnectionUsable = true;
    public bool $failNextSearch = false;
    public int $fetchCount = 0;
    /** @var array<int, true|\Throwable> UIDs whose fetch always throws (true: a RuntimeException). */
    public array $failingFetchUids = [];
    public ?\Closure $beforeFetch = null;
}

final class PollingMailbox implements MailboxInterface
{
    public function __construct(
        private PollingMailboxServer $server,
        private int $maxMessageSizeBytes
    ) {
    }

    public function listFolders(): array
    {
        return $this->server->folders;
    }

    public function ensureFolder(string $folder): void
    {
        if (! in_array($folder, $this->server->folders, true)) {
            $this->server->folders[] = $folder;
        }
    }

    public function uidValidity(?string $folder = null): int
    {
        return $this->server->uidValidity;
    }

    public function uidNext(string $folder): int
    {
        $uids = array_map('intval', array_keys($this->server->inbox));

        return $uids === [] ? 1 : max($uids) + 1;
    }

    public function search(MailboxSearchCriteria $criteria): array
    {
        ++$this->server->searchCount;

        if ($this->server->failNextSearch) {
            $this->server->failNextSearch = false;
            throw new RuntimeException('The scripted search failed.');
        }

        $uids = array_map('intval', array_keys($this->server->inbox));

        if ($criteria->afterUid !== null) {
            $uids = array_values(array_filter(
                $uids,
                static fn (int $uid): bool => $uid > $criteria->afterUid
            ));
        }

        sort($uids, SORT_NUMERIC);

        return $uids;
    }

    public function searchFolder(MailboxSearchCriteria $criteria, string $folder): array
    {
        return $this->search($criteria);
    }

    public function fetch(int $uid): RawMailMessage
    {
        ++$this->server->fetchCount;

        if ($this->server->beforeFetch !== null) {
            ($this->server->beforeFetch)();
        }

        $failure = $this->server->failingFetchUids[$uid] ?? null;

        if ($failure !== null) {
            throw $failure instanceof \Throwable ? $failure : new RuntimeException('The scripted message cannot be read.');
        }

        $raw = $this->server->inbox[$uid] ?? null;

        if (! is_string($raw)) {
            throw new RuntimeException('The scripted message was not found.');
        }

        if (strlen($raw) > $this->maxMessageSizeBytes) {
            if ($this->server->uidValidityAfterOversizedFetch !== null) {
                $this->server->uidValidity = $this->server->uidValidityAfterOversizedFetch;
                $this->server->uidValidityAfterOversizedFetch = null;
            }

            throw new MessageTooLarge(
                strlen($raw),
                $this->maxMessageSizeBytes,
                $this->server->oversizedFetchConnectionUsable
            );
        }

        return new RawMailMessage(
            $uid,
            $raw,
            strlen($raw),
            new DateTimeImmutable('2026-09-25T04:00:00+00:00'),
            []
        );
    }

    public function move(int $uid, string $folder): void
    {
        if ($this->server->moveFailure !== null) {
            throw $this->server->moveFailure;
        }

        if ($this->server->failNextMove) {
            $this->server->failNextMove = false;
            throw new RuntimeException('The scripted move failed.');
        }

        if (! array_key_exists($uid, $this->server->inbox)) {
            throw new RuntimeException('The scripted message was already moved.');
        }

        unset($this->server->inbox[$uid]);
        $this->server->movedTo[$folder] ??= [];
        $this->server->movedTo[$folder][] = $uid;
    }

    public function moveWithReceipt(int $uid, string $folder): ?MailboxMoveReceipt
    {
        $this->move($uid, $folder);

        if (! $this->server->includeCopyUidReceipt) {
            return null;
        }

        return new MailboxMoveReceipt(
            $this->server->processedUidValidity,
            ++$this->server->nextProcessedUid
        );
    }

    public function delete(int $uid, string $folder): void
    {
        if ($this->server->failNextMove) {
            $this->server->failNextMove = false;
            throw new RuntimeException('The scripted delete failed.');
        }

        if (! array_key_exists($uid, $this->server->inbox)) {
            throw new RuntimeException('The scripted message was already deleted.');
        }

        unset($this->server->inbox[$uid]);
        $this->server->movedTo[$folder] ??= [];
        $this->server->movedTo[$folder][] = $uid;
    }

    public function markSeen(int $uid): void
    {
        throw new RuntimeException('The poller must not mark messages seen.');
    }

    public function close(): void
    {
    }
}

final class PollingProcessedMailboxMessageStore extends ProcessedMailboxMessageStore
{
    /**
     * @var list<array{uid: int, uid_validity: int, internal_date: DateTimeImmutable}>
     */
    public array $records = [];

    public function __construct()
    {
    }

    public function recordMoved(
        MailboxSettings $settings,
        MailboxMoveReceipt $receipt,
        DateTimeImmutable $internalDate,
        DateTimeImmutable $recordedAt
    ): void {
        $this->records[] = [
            'uid' => $receipt->destinationUid,
            'uid_validity' => $receipt->destinationUidValidity,
            'internal_date' => $internalDate,
        ];
    }

    public function findExpired(
        MailboxSettings $settings,
        int $uidValidity,
        DateTimeImmutable $cutoff,
        int $limit
    ): array {
        return [];
    }

    public function discardStale(MailboxSettings $settings, int $currentUidValidity): void
    {
    }

    public function deleteOwned(MailboxSettings $settings, int $uidValidity, int $uid): void
    {
    }
}

/** The active mailboxes and their checkpoints. */
final class PollingCheckpointStore extends MailboxRepository
{
    /** @var list<MailboxSettings> */
    public array $mailboxes = [];

    /** @var array<int, MailboxCheckpoint> */
    public array $checkpoints = [];

    public function __construct()
    {
    }

    public function findActiveMailboxes(): array
    {
        return $this->mailboxes;
    }

    /** How many mailboxes exist besides the active ones. */
    public int $switchedOff = 0;

    public function findAllMailboxes(): array
    {
        return array_merge($this->mailboxes, array_fill(0, $this->switchedOff, null));
    }

    public function findCheckpoint(int $sourceId): ?MailboxCheckpoint
    {
        return $this->checkpoints[$sourceId] ?? null;
    }

    public function saveCheckpoint(int $sourceId, MailboxCheckpoint $checkpoint, string $timestamp): void
    {
        $this->checkpoints[$sourceId] = $checkpoint;
    }
}

final class PollingMessageStore extends InboundMessageStore
{
    /** @var list<InboundMessageRecord> */
    public array $records = [];

    public ?int $uniqueKeyRaceId = null;

    public bool $failStores = false;

    public function __construct()
    {
    }

    public function findDuplicate(int $sourceId, string $externalId, ?string $contentHash): ?int
    {
        foreach ($this->records as $index => $record) {
            if (
                $record->sourceId === $sourceId
                && ($contentHash === null ? $record->externalId === $externalId : $record->contentHash === $contentHash)
            ) {
                return $index + 1;
            }
        }

        return null;
    }

    public function hasExternalId(int $sourceId, string $externalId): bool
    {
        foreach ($this->records as $record) {
            if ($record->sourceId === $sourceId && $record->externalId === $externalId) {
                return true;
            }
        }

        return false;
    }

    public function store(InboundMessageRecord $message, string $timestamp): InboundMessageStoreResult
    {
        if ($this->failStores) {
            throw new RuntimeException('The scripted database write failed.');
        }

        if ($this->uniqueKeyRaceId !== null) {
            $duplicateId = $this->uniqueKeyRaceId;
            $this->uniqueKeyRaceId = null;

            return new InboundMessageStoreResult($duplicateId, true);
        }

        $duplicateId = $this->findDuplicate($message->sourceId, $message->externalId, $message->contentHash);

        if ($duplicateId !== null) {
            return new InboundMessageStoreResult($duplicateId, true);
        }

        $this->records[] = $message;

        return new InboundMessageStoreResult(count($this->records), false);
    }
}

final class PollingFileStorage extends PrivateStorage
{
    /** @var array<string, string> */
    public array $files = [];

    public bool $failNextRawWrite = false;

    public bool $failRawWrites = false;

    public function storeRawMessage(string $rawMessage): string
    {
        if ($this->failRawWrites) {
            throw new RuntimeException('The uploads folder is not writable.');
        }

        if ($this->failNextRawWrite) {
            $this->failNextRawWrite = false;
            throw new RuntimeException('The scripted raw file write failed.');
        }

        return $this->save($rawMessage, 'eml');
    }

    public function storeAttachment(string $content, string $extension): string
    {
        return $this->save($content, $extension);
    }

    public function delete(string $relativePath): void
    {
        unset($this->files[$relativePath]);
    }

    public function readRawMessage(string $relativePath): string
    {
        return $this->files[$relativePath] ?? throw new RuntimeException('The scripted file is missing.');
    }

    public function resolveAttachmentPath(string $relativePath): string
    {
        throw new RuntimeException('The poller does not read attachments back.');
    }

    private function save(string $content, string $extension): string
    {
        $path = 'random-' . (count($this->files) + 1) . '.' . $extension;
        $this->files[$path] = $content;

        return $path;
    }
}

final class PollingHealthStore extends MailboxRepository
{
    public ?SourceHealthState $state = null;

    /** @var list<int> The sources that exist; they share $state. */
    public array $known = [MailboxPollingJobTest::SOURCE_ID];

    public function __construct()
    {
    }

    public function findHealth(int $sourceId): ?SourceHealthState
    {
        if (! in_array($sourceId, $this->known, true)) {
            return null;
        }

        return $this->state ?? new SourceHealthState(SourceStatus::ACTIVE, null, null, null, 0, null);
    }

    public function saveHealthIfUnchanged(
        int $sourceId,
        SourceHealthState $expected,
        SourceHealthState $replacement,
        string $updatedAt
    ): bool {
        if (! in_array($sourceId, $this->known, true)) {
            return false;
        }

        $current = $this->findHealth($sourceId);

        if ($current === null || ! $current->equals($expected)) {
            return false;
        }

        $this->state = $replacement;

        return true;
    }
}

final class PollingClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-25T05:00:00+02:00', new DateTimeZone('Africa/Johannesburg'));
    }
}
