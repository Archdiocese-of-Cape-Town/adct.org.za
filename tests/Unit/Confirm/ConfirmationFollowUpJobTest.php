<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm {
    if (! function_exists(__NAMESPACE__ . '\\get_option')) {
        /** Only ConfirmationFollowUpSettings::fromOptions() reads options in this namespace. */
        function get_option(string $option, mixed $default = false): mixed
        {
            return $GLOBALS['adct_test_follow_up_options'][$option] ?? $default;
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Confirm {
    use ADCT\ParishIntake\Confirm\ConfirmationFollowUpJob;
    use ADCT\ParishIntake\Confirm\ConfirmationFollowUpSettings;
    use ADCT\ParishIntake\Infra\Audit\AuditAction;
    use ADCT\ParishIntake\Infra\Mail\MailPriority;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
    use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
    use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
    use DateTimeImmutable;
    use InvalidArgumentException;
    use PHPUnit\Framework\TestCase;

    /** ADR 0029: one reminder, then expiry, for confirmations nobody answered. */
    final class ConfirmationFollowUpJobTest extends TestCase
    {
        private const SENDER = 'parish@example.test';

        private ReplyDatabase $database;
        private QueueingMailer $mailer;
        private MemoryTokenStore $tokens;
        private FakeConfirmations $confirmations;
        private RecordingAudit $audit;
        private MailQueueStatus $originalStatus = MailQueueStatus::SENT;

        protected function setUp(): void
        {
            $this->database = new ReplyDatabase();
            $this->mailer = new QueueingMailer();
            $this->tokens = new MemoryTokenStore();
            $this->confirmations = new FakeConfirmations();
            $this->confirmations->drafts[901] = ConfirmDoubles::batch(senderEmail: self::SENDER);
            $this->audit = new RecordingAudit();
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_follow_up_options']);
        }

        public function testOldUnansweredDraftsExpireAndTheirLinksDie(): void
        {
            $this->database->results = [
                'confirmation_reminded_at IS NULL' => [],
                'SELECT m.id' => [['id' => '901']],
                'SELECT id FROM' => [['id' => '101'], ['id' => '102']],
            ];

            self::assertFalse($this->job()->processNext(null)?->isComplete());

            self::assertStringContainsString("m.confirmation_sent_at <= '2026-10-02 07:15:00' AND m.confirmation_status IN ('queued', 'sent')", $this->database->read('SELECT m.id'));
            $updates = $this->database->writesLike('UPDATE `wp_adct_pi_event_candidates`');
            self::assertCount(2, $updates);
            self::assertStringContainsString("SET status = 'expired', decided_by = 'system'", $updates[0]);
            self::assertStringContainsString("WHERE id = 102 AND status = 'draft'", $updates[1]);
            self::assertSame(['START TRANSACTION', 'COMMIT'], [$this->database->writes[0], $this->database->writes[3]]);
            self::assertSame([['system', AuditAction::CONFIRMATION_EXPIRED, 'event_candidate', 101, ['message_id' => 901, 'days' => 10]]], array_slice($this->audit->writes, 0, 1));
            self::assertCount(2, $this->audit->writes);
            self::assertSame([
                [['confirm', 'deny', 'edit'], 'event_candidate', [101, 102]],
                [['confirm'], 'inbound_message', [901]],
            ], $this->tokens->revoked);
            self::assertSame([], $this->mailer->emails);
        }

        public function testOneReminderGoesToTheOriginalRecipientAndIsMarkedSent(): void
        {
            $this->dueForReminder();

            self::assertFalse($this->job()->processNext(null)?->isComplete());

            self::assertStringContainsString("m.confirmation_sent_at <= '2026-10-09 07:15:00'", $this->database->read('confirmation_reminded_at IS NULL'));
            $email = $this->mailer->emails[0];
            self::assertSame([self::SENDER, 'confirmation-reminder:901:20261009080000'], [$email->recipient, $email->groupKey]);
            self::assertSame(ConfirmationFollowUpJob::SUBJECT, $email->subject);
            self::assertStringContainsString('Unless confirmed, they expire in 7 days', $email->textBody);
            self::assertSame([[901, null, null]], $this->confirmations->draftCalls);
            self::assertStringContainsString('SET confirmation_reminded_at = ', $this->database->write('UPDATE `wp_adct_pi_inbound_messages`'));
        }

        public function testAReminderThatCannotBeSentIsStillMarkedSoItNeverRepeats(): void
        {
            $this->dueForReminder();
            $this->originalStatus = MailQueueStatus::FAILED;

            $this->job()->processNext(null);
            self::assertSame([], $this->mailer->emails);
            self::assertCount(1, $this->database->writesLike('UPDATE `wp_adct_pi_inbound_messages`'));

            $this->originalStatus = MailQueueStatus::SENT;
            $this->job()->processNext(null);
            $this->job()->processNext(null);
            self::assertCount(1, $this->mailer->emails, 'A reminder already queued is not queued again.');
        }

        /** Cron runs every two hours at best, so the days left are counted from the preview, not from the setting. */
        public function testALateReminderNeverPromisesMoreTimeThanIsLeft(): void
        {
            $this->dueForReminder();
            $this->database->results['SELECT confirmation_sent_at'] = [['confirmation_sent_at' => '2026-10-03 08:00:00']];

            $this->job()->processNext(null);

            self::assertStringContainsString('Unless confirmed, they expire in 1 day and', $this->mailer->emails[0]->textBody);
        }

        public function testNothingDueEndsTheRun(): void
        {
            self::assertNull($this->job()->processNext(null));
            self::assertSame([], $this->database->writes);
        }

        public function testSettingsKeepSaneBoundsAndFallBackWhenCorrupt(): void
        {
            self::assertSame([3, 10], [(new ConfirmationFollowUpSettings())->reminderDays, (new ConfirmationFollowUpSettings())->expiryDays]);
            // [3, 28]: the reminder's links would die on day 17 while the draft waited until day 28.
            foreach ([[0, 10], [22, 28], [3, 1], [3, 29], [5, 5], [3, 28], [1, 16]] as [$reminder, $expiry]) {
                try {
                    new ConfirmationFollowUpSettings($reminder, $expiry);
                    self::fail("{$reminder}/{$expiry} days should be refused.");
                } catch (InvalidArgumentException) {
                }
            }
            self::assertSame(28, (new ConfirmationFollowUpSettings(14, 28))->expiryDays, 'the longest pair still within the links');
            $GLOBALS['adct_test_follow_up_options'] = [ConfirmationFollowUpSettings::REMINDER_DAYS_OPTION => '2', ConfirmationFollowUpSettings::EXPIRY_DAYS_OPTION => '5'];
            self::assertSame(5, ConfirmationFollowUpSettings::fromOptions()->expiryDays);
            $GLOBALS['adct_test_follow_up_options'][ConfirmationFollowUpSettings::EXPIRY_DAYS_OPTION] = 'soon';
            self::assertEquals(new ConfirmationFollowUpSettings(), ConfirmationFollowUpSettings::fromOptions());
        }

        private function dueForReminder(): void
        {
            $this->database->results = [
                'confirmation_reminded_at IS NULL' => [['id' => '901']],
                'SELECT m.id' => [],
                'SELECT confirmation_sent_at' => [['confirmation_sent_at' => '2026-10-09 08:00:00']],
            ];
        }

        private function job(): ConfirmationFollowUpJob
        {
            $clock = ConfirmDoubles::clock('2026-10-12 09:15:00');
            $queue = $this->createStub(MailQueueRepository::class);
            $queue->method('findAllByGroupKey')->willReturnCallback(fn (string $key): array => $key === 'confirmation:901'
                ? [new MailQueueRecord(17, new OutboundEmail(self::SENDER, 'Preview', '<p>x</p>', 'x', MailPriority::LOGIN_OR_CONFIRMATION, $key), $this->originalStatus, 1, new DateTimeImmutable(), new DateTimeImmutable())]
                : $this->mailer->byGroupKey($key));

            return new ConfirmationFollowUpJob(
                $this->database,
                $this->confirmations,
                ConfirmDoubles::composer($this->tokens, $clock),
                $this->mailer,
                $queue,
                new ActionTokenService($this->tokens, $clock),
                $this->audit,
                $clock,
                static fn (): ConfirmationFollowUpSettings => new ConfirmationFollowUpSettings()
            );
        }
    }
}
