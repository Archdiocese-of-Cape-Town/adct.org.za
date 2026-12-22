<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ReplyWithChanges;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** ADR 0029: a reply to a confirmation email changes that draft and gets a fresh preview; anything else is new mail. */
final class ReplyWithChangesTest extends TestCase
{
    private const OURS = '<adct-pi.0123456789abcdef0123456789abcdef@adct.example.test>';
    private const SENDER = 'parish@example.test';

    private ReplyDatabase $database;
    private QueueingMailer $mailer;
    private MemoryTokenStore $tokens;
    private FakeConfirmations $confirmations;
    private RecordingAudit $audit;

    /** @var list<MailQueueRecord> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->database = new ReplyDatabase();
        $this->database->rows = [
            'is_auto_reply' => ['sender_email' => self::SENDER, 'auth_results' => null, 'is_auto_reply' => '0'],
            'SELECT confirmation_status' => ['confirmation_status' => 'sent'],
            'parish_contacts' => null,
        ];
        $this->database->results = ['SELECT id, parish_id, fields' => [[
            'id' => '101', 'parish_id' => '11', 'recurrence' => null,
            'fields' => '{"title":"Harvest lunch","event_date":"2027-03-07","event_time":"12:00","event_end_time":"14:00","parish_id":11}',
        ]]];
        $this->mailer = new QueueingMailer();
        $this->tokens = new MemoryTokenStore();
        $this->confirmations = new FakeConfirmations();
        $this->confirmations->drafts[901] = ConfirmDoubles::batch(senderEmail: self::SENDER);
        $this->audit = new RecordingAudit();
        $now = new DateTimeImmutable('2026-10-12 09:00:00');
        $this->sent = [new MailQueueRecord(17, new OutboundEmail(self::SENDER, 'Preview', '<p>x</p>', 'x', MailPriority::LOGIN_OR_CONFIRMATION, 'confirmation:901'), MailQueueStatus::SENT, 1, $now, $now, messageId: self::OURS)];
    }

    public function testAReplyWithANewDateAndTimeUpdatesTheDraftAndSendsAFreshPreview(): void
    {
        $note = $this->handle("Sorry, it moved.\n\nDate: 14/03/2027\nTime: 18:00");

        self::assertSame('Reply to the confirmation email for message #901: changed event_date, event_time, event_end_time on event #101. An updated preview was sent to the sender.', $note);
        $update = stripslashes($this->database->write('UPDATE `wp_adct_pi_event_candidates`'));
        self::assertStringContainsString('"event_date":"2027-03-14"', $update);
        self::assertStringContainsString('"event_time":"18:00"', $update);
        self::assertStringNotContainsString('event_end_time', $update, 'A new start without an end drops the old end.');
        self::assertStringContainsString("WHERE id = 101 AND status = 'draft'", $update);
        self::assertSame(['START TRANSACTION', 'COMMIT'], array_values(array_filter($this->database->writes, static fn (string $sql): bool => in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true))));
        self::assertSame([
            [['confirm', 'deny', 'edit'], 'event_candidate', [101]],
            [['confirm'], 'inbound_message', [901]],
        ], $this->tokens->revoked);
        self::assertSame([self::SENDER, AuditAction::SUBMITTER_REPLIED, 'event_candidate', 101], array_slice($this->audit->writes[0], 0, 4));
        self::assertSame(['event_date', 'event_time', 'event_end_time'], $this->audit->writes[0][4]['changed_fields']);
        self::assertStringContainsString('confirmation_reminded_at = NULL', $this->database->write('UPDATE `wp_adct_pi_inbound_messages`'));

        $email = $this->mailer->emails[0];
        self::assertSame([self::SENDER, 'confirmation-reply:901:950'], [$email->recipient, $email->groupKey]);
        self::assertSame('Updated event preview — please check and confirm', $email->subject);
        self::assertStringContainsString('We updated: date, time, end time. Your reply does not confirm the event', $email->textBody);
        self::assertSame('In-Reply-To: <reply-950@example.test>', $email->threadHeaders?->toHeaderLines()[0]);
        self::assertSame([[901, 101, '<reply-950@example.test>']], $this->confirmations->draftCalls);
        // It shows one draft, so it must not carry a Confirm all link that would confirm the others too.
        self::assertStringNotContainsString('Confirm all', $email->textBody);
        self::assertNotContains('inbound_message', array_map(static fn ($record): string => $record->binding->subjectType, $this->tokens->records));
    }

    /** Review finding: a responder that answers every email cannot loop with us or keep the confirmation alive. */
    public function testAReplyThatChangesNothingKeepsTheClockAndPreviewsStopAfterFive(): void
    {
        $this->handle('Looks good, thank you!');
        self::assertSame([], $this->database->writesLike('UPDATE `wp_adct_pi_inbound_messages`'), 'the reminder and expiry clock keeps running');
        self::assertStringContainsString("group_key LIKE 'confirmation-reply:901:%'", $this->database->read('COUNT(*)'));

        $this->database->rows['COUNT(*)'] = ['total' => '5'];
        $this->mailer->emails = [];
        $note = $this->handle("Date: 14/03/2027\nTime: 18:00", replyId: 951);
        self::assertStringContainsString('not applied. This confirmation has had 5 previews already, so the existing links still work.', (string) $note);
        self::assertSame([], $this->mailer->emails);
    }

    /** Review finding 18: a real change over the cap used to revoke every link and send nothing in its place. */
    public function testAChangeOverThePreviewLimitIsNotAppliedAndLeavesTheLinksWorking(): void
    {
        $this->database->rows['COUNT(*)'] = ['total' => '5'];

        $note = $this->handle("Sorry, it moved.\n\nDate: 14/03/2027\nTime: 18:00", replyId: 951);

        self::assertStringContainsString('not applied', (string) $note);
        self::assertSame([], $this->database->writesLike('UPDATE `wp_adct_pi_event_candidates`'), 'the draft is untouched');
        self::assertSame([], $this->database->writesLike('UPDATE `wp_adct_pi_inbound_messages`'), 'the reminder clock is untouched');
        self::assertSame([], $this->tokens->revoked, 'the submitter keeps working links');
        self::assertSame([], $this->mailer->emails);
        self::assertSame('preview_limit_reached', $this->audit->writes[0][4]['reason']);
        self::assertSame([], $this->audit->writes[0][4]['changed_fields']);
    }

    public function testANewPlaceReplacesTheOldVenueAndItsDirectoryDetails(): void
    {
        $this->database->results['SELECT id, parish_id, fields'][0]['fields'] = '{"title":"Harvest lunch","event_date":"2027-03-07","venue":"Old hall","venue_id":5,"venue_address":"1 Main Road","parish_id":11}';

        // The parser reads an event only with its date, so the reply repeats the date it keeps.
        self::assertStringContainsString('changed venue, venue_id', (string) $this->handle("Date: 07/03/2027\nVenue: Parish Hall"));
        $update = stripslashes($this->database->write('UPDATE `wp_adct_pi_event_candidates`'));
        self::assertStringContainsString('"venue":"Parish Hall"', $update);
        self::assertStringNotContainsString('venue_id', $update);
        self::assertStringNotContainsString('1 Main Road', $update);
    }

    /** ADR 0032: what the sender stated in the reply is theirs, not the AI's. */
    public function testAReplyClearsTheAiMarkOnTheFieldsItChanged(): void
    {
        $this->database->results['SELECT id, parish_id, fields'][0]['fields'] = '{"title":"Harvest lunch","event_date":"2027-03-07","event_time":"12:00","parish_id":11,"ai_fields_filled":["title","event_date"]}';

        $this->handle("Date: 14/03/2027\nTime: 18:00");

        self::assertStringContainsString('"ai_fields_filled":["title"]', stripslashes($this->database->write('UPDATE `wp_adct_pi_event_candidates`')));
    }

    public function testAReplyWithNothingReadableChangesNothingButStillAnswers(): void
    {
        $note = $this->handle('Looks good, thank you!');

        self::assertStringContainsString('no change could be read from it', (string) $note);
        self::assertSame([], $this->database->writesLike('UPDATE `wp_adct_pi_event_candidates`'));
        self::assertSame([], $this->tokens->revoked);
        self::assertSame([], $this->audit->writes[0][4]['changed_fields']);
        self::assertStringContainsString('could not read a new date, time or place', $this->mailer->emails[0]->textBody);
    }

    public function testMailThatIsNotAReplyToOurConfirmationIsLeftToNormalProcessing(): void
    {
        self::assertNull($this->handle('Date: 14/03/2027', '<someone-else@example.test>'));

        $this->sent[0] = new MailQueueRecord(17, new OutboundEmail(self::SENDER, 'Notice', '<p>x</p>', 'x', MailPriority::APPROVER_OR_CHANGE, 'approval:5'), MailQueueStatus::SENT, 1, new DateTimeImmutable(), new DateTimeImmutable(), messageId: self::OURS);
        self::assertNull($this->handle('Date: 14/03/2027'));
        self::assertSame([[], []], [$this->database->writes, $this->mailer->emails]);
    }

    public function testOnlyTheRecipientOrAVerifiedContactOfTheParishMayChangeIt(): void
    {
        $this->database->rows['is_auto_reply']['sender_email'] = 'office@example.test';
        self::assertNull($this->handle('Date: 14/03/2027'));
        self::assertSame([], $this->mailer->emails);

        $this->database->rows['parish_contacts'] = ['id' => '3'];
        self::assertNotNull($this->handle('Date: 14/03/2027'));
        self::assertSame('office@example.test', $this->mailer->emails[0]->recipient);
        self::assertStringContainsString("email = 'office@example.test' AND parish_id = 11 AND trust = 'verified'", $this->database->read('parish_contacts'));
    }

    public function testAutoRepliesDmarcFailuresAndDecidedConfirmationsAreNotChanges(): void
    {
        $this->database->rows['is_auto_reply']['is_auto_reply'] = '1';
        self::assertNull($this->handle('Date: 14/03/2027'));

        $this->database->rows['is_auto_reply']['is_auto_reply'] = '0';
        $this->database->rows['is_auto_reply']['auth_results'] = '{"version":1,"spf":[],"dkim":[],"dmarc":[{"authserv_id":"mx.example.test","result":"fail","trusted":false}]}';
        self::assertNull($this->handle('Date: 14/03/2027'));

        $this->database->rows['is_auto_reply']['auth_results'] = null;
        $this->database->results['SELECT id, parish_id, fields'] = [];
        self::assertNull($this->handle('Date: 14/03/2027'));
        self::assertSame([[], []], [$this->database->writes, $this->mailer->emails]);
    }

    public function testWithSeveralDraftsTheReplyMustNameTheEvent(): void
    {
        $this->database->results['SELECT id, parish_id, fields'][] = ['id' => '102', 'parish_id' => '11', 'recurrence' => null, 'fields' => '{"title":"Choir practice","event_date":"2027-03-08"}'];

        self::assertStringContainsString('no change could be read', (string) $this->handle('Date: 14/03/2027'));
        self::assertSame('which_event_unclear', $this->audit->writes[0][4]['reason']);
        self::assertStringContainsString('could not tell which event', $this->mailer->emails[0]->textBody);
        self::assertSame([901, null, '<reply-950@example.test>'], $this->confirmations->draftCalls[0]);
    }

    public function testARetriedReplyDoesNotQueueASecondPreview(): void
    {
        $this->handle('Date: 14/03/2027');
        $note = $this->handle('Date: 14/03/2027');

        self::assertCount(1, $this->mailer->emails);
        self::assertStringContainsString('already queued', (string) $note);
    }

    private function handle(string $body, string $inReplyTo = self::OURS, int $replyId = 950): ?string
    {
        $reply = new Message('email', '<reply-950@example.test>', self::SENDER, 'Parish', 'Re: Please review your event preview', $body, [], new DateTimeImmutable('2026-10-12 09:00:00'), [
            'Message-ID' => ['<reply-950@example.test>'],
            'In-Reply-To' => [$inReplyTo],
            'References' => ['<original-901@example.test> ' . $inReplyTo],
        ]);
        $queue = $this->createStub(MailQueueRepository::class);
        $queue->method('findByMessageIds')->willReturnCallback(fn (array $ids): array => array_values(array_filter(
            $this->sent,
            static fn (MailQueueRecord $record): bool => in_array($record->messageId, $ids, true)
        )));
        $queue->method('findAllByGroupKey')->willReturnCallback(fn (string $key): array => $this->mailer->byGroupKey($key));
        $clock = ConfirmDoubles::clock('2026-10-12 09:15:00');

        return (new ReplyWithChanges(
            $this->database,
            $queue,
            $this->confirmations,
            ConfirmDoubles::composer($this->tokens, $clock),
            $this->mailer,
            new \ADCT\ParishIntake\Infra\Tokens\ActionTokenService($this->tokens, $clock),
            $this->audit,
            $clock
        ))->handle($replyId, $reply, (new PipelineFactory())->create()->parseAll($reply));
    }
}
