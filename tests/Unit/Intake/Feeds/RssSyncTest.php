<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

require_once __DIR__ . '/FeedDoubles.php';

use ADCT\ParishIntake\Confirm\FoundOnEmail;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\Feeds\FeedStore;
use ADCT\ParishIntake\Intake\Feeds\RssFeedReader;
use ADCT\ParishIntake\Intake\Feeds\RssSync;
use ADCT\ParishIntake\Tests\Unit\Confirm\MemoryTokenStore;
use ADCT\ParishIntake\Tests\Unit\Confirm\QueueingMailer;
use ADCT\ParishIntake\Tests\Unit\Confirm\RecordingAudit;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0033: new web feed items become "found on X, publish?" drafts; repeats from any source are linked. */
final class RssSyncTest extends TestCase
{
    private const CHOIR = [
        'title' => 'Parish Choir Concert', 'event_date' => '2027-02-13', 'event_time' => '18:30',
        'description' => 'The parish choir sings a concert on Saturday 13 February 2027 at 18:30 in the parish hall. All welcome.',
    ];
    private const CONTACT = 'office@fictional-parish.example.test';

    private FeedDatabase $database;
    private RecordingAudit $audit;
    private QueueingMailer $mailer;
    private MemoryTokenStore $tokens;
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->errorLog = ini_set('error_log', '/dev/null'); // the expected failures are logged
        $this->database = new FeedDatabase();
        $this->database->rows['FROM wp_adct_pi_parish_contacts'] = ['email' => self::CONTACT];
        $this->audit = new RecordingAudit();
        $this->mailer = new QueueingMailer();
        $this->tokens = new MemoryTokenStore();
    }

    protected function tearDown(): void
    {
        if ($this->errorLog !== false) {
            ini_set('error_log', $this->errorLog);
        }
    }

    public function testNewEventsAreDraftsAndTheParishContactIsAskedFoundOnX(): void
    {
        self::assertSame([2, true], $this->sync()->sync(self::source(), self::fixture()));

        $inserts = $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates');
        self::assertCount(2, $inserts, 'the choir concert and the feast; not the thank-you note or the past fete');
        foreach ($inserts as $insert) {
            foreach (["'draft'", "'rss'", ', 12,', 'Found on fictional-parish.example.test: https://www.fictional-parish.example.test/news/'] as $fragment) {
                self::assertStringContainsString($fragment, $insert);
            }
            self::assertStringNotContainsString('approved_by', $insert);
        }
        self::assertStringContainsString('Parish Choir Concert', $inserts[0], 'oldest first');
        $items = $this->database->writesLike('INSERT INTO wp_adct_pi_source_items');
        self::assertSame(["'skipped'", "'skipped'", "'active'", "'active'"], array_map(static fn (string $sql): string => preg_match("/'(skipped|active|linked)'/", $sql, $m) === 1 ? $m[0] : '', $items));
        self::assertSame([AuditAction::FEED_ITEM_RECEIVED, AuditAction::FEED_ITEM_RECEIVED], array_column($this->audit->writes, 1));

        self::assertCount(1, $this->mailer->emails);
        $email = $this->mailer->emails[0];
        self::assertSame(self::CONTACT, $email->recipient);
        self::assertSame('found-on:12:103', $email->groupKey);
        self::assertStringStartsWith('Found on fictional-parish.example.test: publish it?', $email->subject);
        self::assertStringContainsString('Event 2: Feast Day Mass', $email->textBody);
        self::assertSame(4, substr_count($email->textBody, 'https://adct.example.test/t/'), 'a Yes and a No link per event');
        self::assertCount(4, $this->tokens->records);
    }

    public function testWithNoVerifiedContactTheEventsGoStraightToReviewUnconfirmed(): void
    {
        $this->database->rows['FROM wp_adct_pi_parish_contacts'] = null;

        self::assertSame([2, true], $this->sync()->sync(self::source(), self::fixture()));

        foreach ($this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates') as $insert) {
            self::assertStringContainsString("'awaiting_approval'", $insert);
            self::assertStringContainsString('No verified parish contact could be asked', $insert);
        }
        self::assertSame([], $this->mailer->emails);
    }

    /** E13: an event the parish already has queued (any source) or published is linked, not queued again. */
    public function testAnEventAlreadyQueuedOrPublishedIsLinkedNotRecreated(): void
    {
        $this->database->results["c.status IN ('draft', 'awaiting_approval'"] = [
            ['id' => '77', 'parish_id' => '4', 'fields' => json_encode(self::CHOIR), 'recurrence' => null, 'status' => 'awaiting_approval', 'live_event' => null],
        ];
        self::assertSame([1, true], $this->sync()->sync(self::source(), self::fixture()));

        self::assertCount(1, $this->database->writesLike('INSERT INTO wp_adct_pi_event_candidates'));
        self::assertContains([
            'source:12', AuditAction::FEED_ITEM_LINKED, 'event_candidate', 77,
            ['source_id' => 12, 'link' => 'https://www.fictional-parish.example.test/news/choir-concert', 'title' => 'Parish Choir Concert'],
        ], $this->audit->writes);
        self::assertStringContainsString("'linked', NULLIF(77, 0), NULLIF(0, 0)", implode("\n", $this->database->writesLike('INSERT INTO wp_adct_pi_source_items')));

        // Published: linked to the live event.
        $this->tearDown();
        $this->setUp();
        $this->database->results["c.status IN ('draft', 'awaiting_approval'"] = [
            ['id' => '78', 'parish_id' => '4', 'fields' => json_encode(self::CHOIR), 'recurrence' => null, 'status' => 'published', 'live_event' => '40'],
        ];
        $this->sync()->sync(self::source(), self::fixture());
        self::assertSame([AuditAction::FEED_ITEM_LINKED, 'event', 40], array_slice(array_values(array_filter($this->audit->writes, static fn (array $w): bool => $w[1] === AuditAction::FEED_ITEM_LINKED))[0], 1, 3));
    }

    public function testWhenTheQuestionCannotBeQueuedTheDraftsGoToReview(): void
    {
        $this->mailer->failWith = new RuntimeException('queue down');

        $this->sync()->sync(self::source(), self::fixture());

        $released = $this->database->writesLike("UPDATE wp_adct_pi_event_candidates SET status = 'awaiting_approval'");
        self::assertCount(2, $released);
        self::assertStringContainsString("WHERE id = 103 AND status = 'draft'", $released[0]);
        self::assertSame('released', end($this->audit->writes)[4]['action']);
    }

    public function testABigFeedIsReadTenItemsAPollAndAnUnreadablePostIsSkipped(): void
    {
        $items = '';
        for ($i = 0; $i < RssSync::PER_POLL + 2; ++$i) {
            $items .= '<item><title>News ' . $i . '</title><link>https://www.fictional-parish.example.test/n/' . $i . '</link>'
                . '<pubDate>Fri, 11 Dec 2026 09:00:00 +0200</pubDate><description>Nothing on.</description></item>';
        }
        $body = '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title>' . $items . '</channel></rss>';
        $sync = $this->sync(static fn () => throw new RuntimeException('parser broke'));

        self::assertSame([0, false], $sync->sync(self::source(), $body));
        self::assertCount(RssSync::PER_POLL, $this->database->writesLike('INSERT INTO wp_adct_pi_source_items'));
    }

    public function testUnansweredQuestionsExpireOnceTheirLinksHave(): void
    {
        $this->database->results['c.message_id IS NULL AND c.created_at <'] = [['id' => '103'], ['id' => '105']];

        self::assertSame(2, $this->sync()->expireUnanswered(self::source()));

        self::assertStringContainsString("c.source_id = 12 AND c.status = 'draft' AND c.message_id IS NULL AND c.created_at < '2026-11-29 08:00:00'", $this->database->reads[0]);
        self::assertCount(2, $this->database->writesLike("UPDATE wp_adct_pi_event_candidates SET status = 'expired'"));
        self::assertSame([AuditAction::CONFIRMATION_EXPIRED, AuditAction::CONFIRMATION_EXPIRED], array_column($this->audit->writes, 1));
    }

    private function sync(?\Closure $pipeline = null): RssSync
    {
        $clock = new FeedClock();

        return new RssSync(
            new RssFeedReader(),
            new FeedStore($this->database, $this->audit),
            new EventCandidateStore(new EventCandidateRepository($this->database)),
            $pipeline ?? static fn () => (new PipelineFactory($clock))->create(),
            new FoundOnEmail(new ActionTokenService($this->tokens, $clock), static fn (string $token): string => 'https://adct.example.test/t/' . $token),
            $this->mailer,
            $clock
        );
    }

    private static function source(): Source
    {
        return new Source(12, 4, SourceType::RSS, 'https://www.fictional-parish.example.test/feed/');
    }

    private static function fixture(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/parish-news.rss');
    }
}
