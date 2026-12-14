<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

require_once __DIR__ . '/FeedDoubles.php';

use ADCT\ParishIntake\Confirm\FoundOnEmail;
use ADCT\ParishIntake\Core\Parsing\PipelineFactory;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Http\HttpResponse;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\Feeds\FacebookPageAdapter;
use ADCT\ParishIntake\Intake\Feeds\FeedPoller;
use ADCT\ParishIntake\Intake\Feeds\FeedStore;
use ADCT\ParishIntake\Intake\Feeds\IcsFeedParser;
use ADCT\ParishIntake\Intake\Feeds\RssFeedReader;
use ADCT\ParishIntake\Intake\Feeds\RssSync;
use ADCT\ParishIntake\Intake\Feeds\WhatsAppCloudAdapter;
use ADCT\ParishIntake\Intake\SourceRepository;
use ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority;
use ADCT\ParishIntake\Tests\Unit\Confirm\MemoryTokenStore;
use ADCT\ParishIntake\Tests\Unit\Confirm\QueueingMailer;
use ADCT\ParishIntake\Tests\Unit\Confirm\RecordingAudit;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ADR 0033: the poller reads web feeds; Facebook and WhatsApp adapters are registered, disabled and say why. */
final class ChannelAdaptersTest extends TestCase
{
    public function testTheFacebookAndWhatsAppAdaptersAreDisabledAndSayWhatIsNotConfigured(): void
    {
        self::assertFalse(FacebookPageAdapter::ENABLED);
        self::assertFalse(WhatsAppCloudAdapter::ENABLED);
        foreach ([
            [new FacebookPageAdapter(), new Source(3, 4, SourceType::FACEBOOK_PAGE, 'https://www.facebook.com/fictional-parish'), 'Facebook Page sources are not configured: the archdiocese needs a Meta app'],
            [new WhatsAppCloudAdapter(), new Source(5, 4, SourceType::WHATSAPP_FORWARD, 'Parish WhatsApp group'), 'WhatsApp sources are not configured: there is no WhatsApp Business Cloud API number'],
        ] as [$adapter, $source, $message]) {
            try {
                $adapter->poll($source);
                self::fail('A disabled adapter read a source.');
            } catch (RuntimeException $failure) {
                self::assertStringStartsWith($message, $failure->getMessage());
                self::assertStringContainsString('docs/phase-3-channels.md', $failure->getMessage());
            }
        }
    }

    public function testThePollerSendsAFacebookSourceToItsAdapterWithoutAnyRequest(): void
    {
        $http = new FakeFeedHttp([]);

        $this->expectExceptionMessage('Facebook Page sources are not configured');
        try {
            $this->poller($http)->poll(new Source(3, 4, SourceType::FACEBOOK_PAGE, 'https://www.facebook.com/fictional-parish'));
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testAWebPageSourceWithNoAdapterIsRefused(): void
    {
        $this->expectExceptionMessage('Only calendar, PDF and web feed sources are polled.');

        $this->poller(new FakeFeedHttp([]))->poll(new Source(3, 4, SourceType::WEB_PAGE, 'https://parish.example.test/'));
    }

    public function testAWebFeedIsFetchedWithItsOwnCapThenReadAndItsValidatorsSaved(): void
    {
        $database = new FeedDatabase();
        $body = (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/feeds/parish-news.rss');
        $http = new FakeFeedHttp([new HttpResponse(200, $body, ['etag' => '"r1"'])]);

        self::assertSame(2, $this->poller($http, $database)->poll(new Source(12, 4, SourceType::RSS, 'https://www.fictional-parish.example.test/feed/')));

        self::assertSame(FeedPoller::RSS_MAX_BYTES, $http->requests[0]['max']);
        self::assertStringContainsString("c.message_id IS NULL AND c.created_at < '2026-11-29 08:00:00'", $database->reads[0], 'unanswered questions expire first');
        self::assertCount(2, $database->writesLike('INSERT INTO wp_adct_pi_event_candidates'));
        self::assertStringContainsString('\"etag\":\"\\\\\"r1\\\\\"\"', implode("\n", $database->writesLike('UPDATE wp_adct_pi_sources SET `checkpoint`')));
    }

    private function poller(FakeFeedHttp $http, ?FeedDatabase $database = null): FeedPoller
    {
        $database ??= new FeedDatabase();
        $clock = new FeedClock();
        $store = new FeedStore($database, new RecordingAudit());
        $candidates = new EventCandidateStore(new EventCandidateRepository($database));
        $pipeline = static fn () => (new PipelineFactory($clock))->create();

        return new FeedPoller(
            $http,
            new SourceRepository($database, $clock),
            $store,
            new IcsFeedParser(new DateTimeZone('Africa/Johannesburg')),
            new FakePdfText(PdfExtractionResult::failed('unused')),
            $candidates,
            $pipeline,
            new ReviewRequiredPublicationAuthority(),
            static function (int $id): void {
            },
            $clock,
            new RssSync(new RssFeedReader(), $store, $candidates, $pipeline, new FoundOnEmail(new ActionTokenService(new MemoryTokenStore(), $clock), static fn (string $t): string => 'https://adct.example.test/t/' . $t), new QueueingMailer(), $clock),
            [new FacebookPageAdapter(), new WhatsAppCloudAdapter()]
        );
    }
}
