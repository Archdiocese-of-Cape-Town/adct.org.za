<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Public;

require_once __DIR__ . '/../../Support/WordPressEventEditorStubs.php';
require_once __DIR__ . '/../../Support/WordPressPublicEventStubs.php';
require_once __DIR__ . '/PublicTestDoubles.php';

use ADCT\ParishIntake\Core\Events\KnownPlace;
use ADCT\ParishIntake\Core\Events\SuburbResolver;
use ADCT\ParishIntake\Core\Ports\PlaceCoordinateLookupInterface;
use ADCT\ParishIntake\Public\EventListing;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

final class EventListingTest extends TestCase
{
    private const FORM = '//form[@class="adct-events__filters"]';

    private PublicFakeWpdb $wpdb;

    protected function setUp(): void
    {
        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/events/';
        $GLOBALS['adct_public_transients'] = [];
        $GLOBALS['adct_public_terms'] = [PublicTestDoubles::term(7, 'Social', 'social')];
        $GLOBALS['adct_public_object_terms'] = [101 => [PublicTestDoubles::term(7, 'Social', 'social')]];
        $GLOBALS['adct_public_posts'] = [
            101 => PublicTestDoubles::wpPost(101, 'Parish braai'),
            102 => PublicTestDoubles::wpPost(102, 'Draft notice', 'draft'),
        ];
        $GLOBALS['adct_publishing_meta'] = [101 => ['venue_id' => '9', 'featured' => '1', 'rrule' => 'FREQ=WEEKLY']];
        $this->wpdb = new PublicFakeWpdb();
        $this->wpdb->answers = [
            'adct_pi_parishes WHERE' => [['id' => '3', 'name' => 'St Mary']],
            'adct_pi_deaneries WHERE' => [['id' => '2', 'name' => 'Central']],
            'adct_pi_venues' => [['id' => '9', 'name' => 'Church hall']],
        ];
        $this->wpdb->rows = [
            $this->row(101, '2026-12-10 16:00:00', '2026-12-10 17:00:00', 1.5),
            $this->row(102, '2026-12-10 18:00:00', null, 2.0),
        ];
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        $_GET = [];
        unset($GLOBALS['wpdb'], $GLOBALS['adct_public_posts'], $GLOBALS['adct_public_terms'], $GLOBALS['adct_public_object_terms'], $GLOBALS['adct_public_transients'], $_SERVER['REQUEST_URI']);
        $GLOBALS['adct_publishing_meta'] = [];
    }

    public function testTheSuburbBoxAndRadiusAreSubmittedWithTheFilterForm(): void
    {
        $_GET = ['adct_suburb' => 'Claremont', 'adct_radius_km' => '10'];
        $xpath = $this->dom($this->listing()->block(['period' => 'upcoming']));

        self::assertSame(1, $xpath->query(self::FORM . '//input[@name="adct_suburb"][@value="Claremont"][not(@disabled)]')->length);
        self::assertSame(1, $xpath->query(self::FORM . '//button[@class="adct-nearme__suburb"]')->length, 'Sort by this suburb must submit the form.');
        self::assertSame(1, $xpath->query(self::FORM . '//select[@name="adct_radius_km"]/option[@selected][@value="10"]')->length);
        self::assertSame(1, $xpath->query('//*[@name="adct_suburb"]')->length, 'No duplicate suburb field.');
        self::assertSame(1, $xpath->query('//*[@name="adct_radius_km"]')->length, 'No duplicate radius field.');
    }

    public function testABrowserLocationIsKeptInHiddenFieldsAndTheSuburbBoxStartsHidden(): void
    {
        $plain = $this->listing()->block(['period' => 'upcoming']);
        self::assertMatchesRegularExpression('/<p class="adct-nearme__fallback"[^>]*\shidden>/', $plain);
        self::assertSame(1, $this->dom($plain)->query(self::FORM . '//input[@name="adct_suburb"][@disabled]')->length, 'Fix: a hidden, empty suburb box must not add adct_suburb= to every filter submit.');

        $_GET = ['adct_lat' => '-33.900000', 'adct_lng' => '18.400000', 'adct_radius_km' => '25'];
        $xpath = $this->dom($this->listing()->block(['period' => 'upcoming']));
        self::assertSame(1, $xpath->query(self::FORM . '//input[@type="hidden"][@name="adct_lat"][@value="-33.9"]')->length);
        self::assertSame(1, $xpath->query(self::FORM . '//input[@type="hidden"][@name="adct_lng"][@value="18.4"]')->length);
        self::assertSame(1, $xpath->query('//*[@name="adct_radius_km"]')->length);
    }

    public function testATypedSuburbWinsOverEarlierBrowserCoordinates(): void
    {
        $_GET = ['adct_lat' => '-33.900000', 'adct_lng' => '18.400000', 'adct_suburb' => 'Claremont'];
        $html = $this->listing()->block(['period' => 'upcoming']);

        self::assertStringContainsString('Sorted by distance from <strong>Claremont</strong>', $html);
        self::assertStringNotContainsString('name="adct_lat"', $html);
        self::assertSame([-33.98, -33.98, 18.46], array_slice($this->occurrenceQuery()[1], 0, 3));
    }

    public function testTheWayBackToDateOrderPointsAtTheListingPageEvenFromTheRestEndpoint(): void
    {
        $_SERVER['REQUEST_URI'] = '/wp-json/adct-parish-intake/v1/events?adct_lat=-33.9&page_url=x';
        $request = new \WP_REST_Request('GET', '/adct-parish-intake/v1/events');
        foreach (['adct_lat' => '-33.900000', 'adct_lng' => '18.400000', 'adct_radius_km' => '25', 'adct_parish' => '3', 'page_url' => 'https://adct.org.za/events/'] as $key => $value) {
            $request->set_param($key, $value);
        }
        $response = $this->listing()->rest($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);

        preg_match('/<a href="([^"]+)">Show all events by date instead<\/a>/', $response->get_data()['html'], $match);
        $href = html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5);
        self::assertStringStartsWith('https://adct.org.za/events/?', $href);
        self::assertStringContainsString('adct_parish=3', $href);
        foreach (['wp-json', 'page_url', 'adct_lat', 'adct_radius_km'] as $absent) {
            self::assertStringNotContainsString($absent, $href);
        }
    }

    public function testRestRefusesAPageOutsideTheSite(): void
    {
        $request = new \WP_REST_Request('GET', '/adct-parish-intake/v1/events');
        $request->set_param('page_url', 'https://elsewhere.test/events/');
        $error = $this->listing()->rest($request);

        self::assertInstanceOf(\WP_Error::class, $error);
        self::assertSame(400, $error->get_error_data()['status']);
    }

    public function testCardsShowOnlyPublishedEventsWithTheirDetails(): void
    {
        $html = $this->listing()->block(['period' => 'upcoming']);

        self::assertStringContainsString('<h2><time datetime="2026-12-10">Thursday 10 December 2026</time></h2>', $html);
        self::assertStringContainsString('<li class="adct-events__card adct-events__card--featured adct-events__card--recurring">', $html);
        self::assertStringContainsString('<time datetime="2026-12-10T18:00+02:00">18:00 - 19:00</time>', $html);
        self::assertStringContainsString('<p>St Mary</p><p>Church hall</p>', $html);
        self::assertStringContainsString('<span class="adct-events__badge">Social</span> <span class="adct-events__badge">Recurring</span> <span class="adct-events__badge">Featured</span> </li>', $html);
        self::assertStringContainsString('Showing 1 matching events on this page.', $html);
        self::assertStringNotContainsString('Draft notice', $html);
        self::assertStringContainsString('href="https://adct.org.za/?adct_ics=1"', $html);
        self::assertStringContainsString('href="webcal://adct.org.za/?adct_ics=1"', $html);
    }

    public function testPagesLinkForwardAndBackWithTheSelection(): void
    {
        $this->wpdb->rows = array_map(fn (int $i): array => $this->row(101, '2026-12-1' . ($i % 10) . ' 16:00:00', null, null), range(0, 20));
        $first = $this->listing()->block(['period' => 'upcoming']);
        self::assertStringContainsString('href="/events/?adct_period=upcoming&amp;adct_page=2">More events</a>', $first);
        self::assertStringNotContainsString('Previous page', $first);
        self::assertSame([21, 0], array_slice($this->occurrenceQuery()[1], -2));

        $_GET = ['adct_page' => '2', 'adct_parish' => '3'];
        $this->wpdb->queries = [];
        $second = $this->listing()->block(['period' => 'upcoming']);
        self::assertStringContainsString('href="/events/?adct_period=upcoming&amp;adct_parish=3&amp;adct_page=1">Previous page</a>', $second);
        self::assertSame([21, 20], array_slice($this->occurrenceQuery()[1], -2));
    }

    public function testEveryFilterCombinationKeepsPlaceholdersAndArgumentsAligned(): void
    {
        $_GET = [
            'adct_collapse' => '1', 'adct_pin' => '1', 'adct_parish' => '3', 'adct_deanery' => '2',
            'adct_types' => ['7'], 'adct_suburb' => 'Claremont', 'adct_radius_km' => '50',
        ];
        $this->listing()->block(['period' => 'upcoming']);
        [$sql, $args] = $this->occurrenceQuery();

        self::assertSame(preg_match_all('/%[sdf]/', $sql), count($args));
        self::assertSame([-33.98, -33.98, 18.46, 'adct_event', 'publish'], array_slice($args, 0, 5));
        self::assertSame([-33.98, -33.98, 18.46, 50.0, -33.98, -33.98, 18.46, 21, 0], array_slice($args, -9));
    }

    public function testOnlyUnfilteredPresetPagesAreCached(): void
    {
        $this->listing()->block(['period' => 'upcoming']);
        $this->listing()->block(['period' => 'upcoming']);
        self::assertArrayHasKey('adct_pi_list_v3_upcoming_1_00', $GLOBALS['adct_public_transients']);
        self::assertCount(1, array_filter($this->wpdb->queries, static fn (array $q): bool => str_contains($q[0], 'adct_pi_occurrences o')));

        $_GET = ['adct_parish' => '3'];
        $GLOBALS['adct_public_transients'] = [];
        $this->listing()->block(['period' => 'upcoming']);
        self::assertSame([], $GLOBALS['adct_public_transients']);
    }

    public function testUnknownChoicesAreReportedToTheVisitor(): void
    {
        $_GET = ['adct_parish' => '99'];
        self::assertSame('<p role="alert">Choose an available parish.</p>', $this->listing()->block(['period' => 'upcoming']));

        $_GET = ['adct_suburb' => 'Nowhere'];
        self::assertStringContainsString('We do not have a location for that suburb', $this->listing()->block(['period' => 'upcoming']));
    }

    private function listing(): EventListing
    {
        $lookup = new class implements PlaceCoordinateLookupInterface {
            public function placesWithCoordinates(int $limit): array
            {
                return [new KnownPlace('Claremont', -33.98, 18.46)];
            }

            public function suburbNames(int $limit): array
            {
                return ['Claremont'];
            }
        };

        return new EventListing(
            new PublicFixedClock('2026-12-06T08:00:00Z'),
            new DateTimeZone('Africa/Johannesburg'),
            '/plugin/adct-parish-intake.php',
            new PublicFixedGeneration(),
            new SuburbResolver($lookup)
        );
    }

    /** @return array<string, mixed> */
    private function row(int $eventId, string $start, ?string $end, ?float $distance): array
    {
        return [
            'event_id' => (string) $eventId,
            'start_utc' => $start,
            'end_utc' => $end,
            'start_local_date' => substr($start, 0, 10),
            'is_cancelled' => '0',
            'parish_name' => 'St Mary',
            'distance_km' => $distance,
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function occurrenceQuery(): array
    {
        foreach ($this->wpdb->queries as $query) {
            if (str_contains($query[0], 'adct_pi_occurrences o')) {
                return $query;
            }
        }
        self::fail('No occurrence query was prepared.');
    }

    private function dom(string $html): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="UTF-8">' . $html));

        return new DOMXPath($document);
    }
}
