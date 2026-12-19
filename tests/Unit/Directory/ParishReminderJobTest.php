<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../Support/DirectoryWordPressStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Directory {
    use ADCT\ParishIntake\Directory\FollowUpRepository;
    use ADCT\ParishIntake\Directory\ParishReminderJob;
    use ADCT\ParishIntake\Directory\ParishReminderSettings;
    use ADCT\ParishIntake\Infra\Audit\AuditAction;
    use ADCT\ParishIntake\Infra\Jobs\JobState;
    use ADCT\ParishIntake\Infra\Mail\MailPriority;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
    use ADCT\ParishIntake\Tests\Unit\Confirm\ConfirmDoubles;
    use ADCT\ParishIntake\Tests\Unit\Confirm\QueueingMailer;
    use ADCT\ParishIntake\Tests\Unit\Confirm\RecordingAudit;
    use ADCT\ParishIntake\Tests\Unit\Confirm\ReplyDatabase;
    use DateTimeImmutable;
        use InvalidArgumentException;
    use PHPUnit\Framework\TestCase;

    /** ADR 0030: reminders to overdue parishes, off by default and capped per parish. */
    final class ParishReminderJobTest extends TestCase
    {
        private ReplyDatabase $database;
        private QueueingMailer $mailer;
        private RecordingAudit $audit;
        private ParishReminderSettings $settings;

        protected function setUp(): void
        {
            $this->database = new ReplyDatabase();
            $this->mailer = new QueueingMailer();
            $this->audit = new RecordingAudit();
            $this->settings = new ParishReminderSettings(true);
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_directory_options']);
        }

        public function testAnOverdueParishsOptedInContactsGetOneLowPriorityReminder(): void
        {
            $this->parishes([self::parish(4, '2026-08-01 08:00:00')]);
            $this->database->results['SELECT DISTINCT email'] = [['email' => 'office@stmary.example.test'], ['email' => 'priest@stmary.example.test']];

            $step = $this->job()->processNext(null);

            self::assertSame('4', $step?->checkpoint());
            self::assertFalse($step->isComplete());
            self::assertStringContainsString("p.id > 0 AND p.status = 'active' AND p.reminders_enabled = 1", $this->database->read('SELECT p.id'));
            self::assertStringContainsString("receives_reminders = 1 AND trust IN ('unknown', 'verified')", $this->database->read('SELECT DISTINCT email'));
            self::assertCount(2, $this->mailer->emails);
            $email = $this->mailer->emails[0];
            self::assertSame('office@stmary.example.test', $email->recipient);
            self::assertSame('Any events coming up at St Mary & Joseph?', $email->subject);
            self::assertSame(MailPriority::REMINDER_OR_DIGEST, $email->priority);
            self::assertSame('parish-reminder:4:20261012', $email->groupKey);
            self::assertStringContainsString('was on 1 August 2026', $email->textBody);
            self::assertStringContainsString('at most one of these every 30 days', $email->textBody);
            self::assertStringContainsString('St Mary &amp; Joseph', $email->htmlBody);
            $logged = $this->database->write('INSERT INTO `wp_adct_pi_follow_ups`');
            self::assertStringContainsString("(4,'inactivity_reminder','email','2026-10-12 07:15:00','queued','2 contact(s); 41 day(s) overdue'", $logged);
            self::assertSame([['system', AuditAction::PARISH_REMINDED, 'parish', 4, ['recipients' => 2, 'days_overdue' => 41, 'cadence_days' => 30]]], $this->audit->writes);
        }

        public function testAParishRemindedWithinItsPeriodOrNotYetDueIsLeftAlone(): void
        {
            $this->parishes([
                self::parish(4, '2026-08-01 08:00:00', lastReminder: '2026-09-20 07:00:00'),
                self::parish(5, '2026-10-01 08:00:00'),
                self::parish(6, null, cadence: '0'),
            ]);

            self::assertSame('6', $this->job()->processNext(null)?->checkpoint());

            self::assertSame([], $this->mailer->emails);
            self::assertSame([], $this->database->writes);
            self::assertSame([], $this->audit->writes);
        }

        public function testAParishWithNobodyOptedInIsLoggedSoTheGapStillApplies(): void
        {
            $this->parishes([self::parish(7, null, created: '2026-01-01 00:00:00')]);

            $this->job()->processNext(null);

            self::assertSame([], $this->mailer->emails);
            self::assertStringContainsString("'no_recipient','0 contact(s);", $this->database->write('INSERT INTO `wp_adct_pi_follow_ups`'));
            self::assertSame(0, $this->audit->writes[0][4]['recipients']);
        }

        public function testAContactAlreadyRemindedTodayIsNotQueuedAgain(): void
        {
            $this->parishes([self::parish(4, '2026-08-01 08:00:00')]);
            $this->database->results['SELECT DISTINCT email'] = [['email' => 'office@stmary.example.test']];
            $this->mailer->enqueue(new \ADCT\ParishIntake\Infra\Mail\OutboundEmail('office@stmary.example.test', 'Earlier', '<p>x</p>', 'x', MailPriority::REMINDER_OR_DIGEST, 'parish-reminder:4:20261012'));

            $this->job()->processNext(null);

            self::assertCount(1, $this->mailer->emails);
        }

        public function testAnEmptyBatchEndsTheRunAndTheSwitchStopsEverything(): void
        {
            $this->parishes([]);
            self::assertNull($this->job()->processNext(null));
            self::assertTrue($this->job()->processNext('9')?->isComplete());

            $this->settings = new ParishReminderSettings(false);
            $this->parishes([self::parish(4, '2026-08-01 08:00:00')]);
            $job = $this->job();
            self::assertFalse($job->isDue(new DateTimeImmutable('2026-10-12'), new JobState()));
            self::assertTrue($job->processNext(null)?->isComplete());
            self::assertSame([], $this->mailer->emails);
            self::assertSame('parish_reminders', $job->id());
        }

        public function testSettingsAreOffByDefaultKeepSaneBoundsAndFallBackWhenCorrupt(): void
        {
            self::assertEquals(new ParishReminderSettings(false, 30, 14), ParishReminderSettings::fromOptions());
            $GLOBALS['adct_directory_options'] = [
                ParishReminderSettings::ENABLED_OPTION => '1',
                ParishReminderSettings::CADENCE_OPTION => '60',
                ParishReminderSettings::GAP_OPTION => 'often',
            ];
            self::assertEquals(new ParishReminderSettings(true), ParishReminderSettings::fromOptions());
            self::assertEquals(new ParishReminderSettings(true, 60, 7), ParishReminderSettings::fromValues(true, '60', '7'));
            foreach ([['0', '7'], ['30', '366'], ['30', 'x']] as [$cadence, $gap]) {
                try {
                    ParishReminderSettings::fromValues(true, $cadence, $gap);
                    self::fail('Accepted ' . $cadence . '/' . $gap);
                } catch (InvalidArgumentException) {
                    self::addToAssertionCount(1);
                }
            }
        }

        /** @param list<array<string, mixed>> $rows */
        private function parishes(array $rows): void
        {
            $this->database->results = ['SELECT p.id' => $rows];
        }

        /** @return array<string, mixed> */
        private static function parish(int $id, ?string $lastReceived, ?string $lastReminder = null, ?string $cadence = null, string $created = '2025-01-01 00:00:00'): array
        {
            return [
                'id' => (string) $id, 'name' => 'St Mary & Joseph', 'expected_cadence_days' => $cadence,
                'last_received_at' => $lastReceived, 'created_at' => $created, 'last_reminder_at' => $lastReminder,
            ];
        }

        private function job(): ParishReminderJob
        {
            $clock = ConfirmDoubles::clock('2026-10-12 09:15:00');
            $queue = $this->createStub(MailQueueRepository::class);
            $queue->method('findByRecipientAndGroupKey')->willReturnCallback($this->mailer->byRecipientAndGroupKey(...));
            $settings = $this->settings;

            return new ParishReminderJob(
                $this->database,
                $this->mailer,
                $queue,
                new FollowUpRepository($this->database, $clock),
                $this->audit,
                $clock,
                static fn (): ParishReminderSettings => $settings
            );
        }
    }
}
