<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Public;

use ADCT\ParishIntake\Core\Events\IcsCalendar;
use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** The public `?adct_ics=1` calendar feed, optionally filtered by parish, event type or one event. */
final class IcsFeed
{
    private const MAX_EVENTS = 500;
    private const CACHE_KEY = 'adct_pi_ics_all';
    private const ID = '/\A[1-9][0-9]{0,9}\z/D';

    public function __construct(
        private ClockInterface $clock,
        private EventListingGeneration $generation,
        private IcsCalendar $calendar
    ) {
    }

    public static function url(?int $parish = null, ?string $type = null, ?int $eventId = null): string
    {
        $query = array_filter(['adct_ics' => '1', 'parish' => $parish, 'type' => $type, 'event' => $eventId], static fn ($v) => $v !== null);

        return add_query_arg($query, home_url('/'));
    }

    public function handleRequest(): void
    {
        if (! isset($_GET['adct_ics'])) {
            return;
        }
        $method = $_SERVER['REQUEST_METHOD'];
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            status_header(405);
            exit;
        }
        $arg = static fn (string $key): mixed => isset($_GET[$key]) ? wp_unslash($_GET[$key]) : null;
        try {
            $event = $arg('event');
            if ($arg('adct_ics') !== '1' || ($event !== null && (! is_string($event) || preg_match(self::ID, $event) !== 1))) {
                throw new InvalidArgumentException('Invalid calendar feed request.');
            }
            $response = $this->response($arg('parish'), $arg('type'), $event === null ? null : (int) $event);
            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: inline; filename="adct-events.ics"');
            header('Cache-Control: public, max-age=60');
            header('ETag: ' . $response['etag']);
            header('Last-Modified: ' . $response['last_modified']);
            $match = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
            $since = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
            if ($match !== null ? trim((string) $match) === $response['etag']
                : ($since !== null && strtotime((string) $since) >= strtotime($response['last_modified']))) {
                status_header(304);
                exit;
            }
            if ($method === 'GET') {
                echo $response['body'];
            }
        } catch (InvalidArgumentException) {
            status_header(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invalid calendar feed filter.';
        } catch (Throwable $error) {
            error_log('[ADCT Parish Intake] Calendar feed failed: ' . $error->getMessage());
            status_header(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Calendar feed temporarily unavailable.';
        }
        exit;
    }

    /**
     * InvalidArgumentException means a bad request; RuntimeException a server-side failure.
     *
     * @return array{body: string, etag: string, last_modified: string}
     */
    public function response(mixed $parish = null, mixed $type = null, mixed $eventId = null): array
    {
        if ($parish !== null && (! is_string($parish) || preg_match(self::ID, $parish) !== 1 || (int) $parish > 2147483647)) {
            throw new InvalidArgumentException('Invalid parish filter.');
        }
        if ($type !== null && (! is_string($type) || strlen($type) > 100
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $type) !== 1)) {
            throw new InvalidArgumentException('Invalid event type filter.');
        }
        if ($eventId !== null && (! is_int($eventId) || $eventId < 1)) {
            throw new InvalidArgumentException('Invalid event filter.');
        }
        if ($eventId !== null && ($parish !== null || $type !== null)) {
            throw new InvalidArgumentException('Single-event calendar feeds cannot be combined with filters.');
        }
        $parishId = $parish === null ? null : (int) $parish;
        $termId = null;
        if ($type !== null) {
            $term = get_term_by(ctype_digit($type) ? 'id' : 'slug', ctype_digit($type) ? (int) $type : $type, EventPostType::TAXONOMY);
            if (! $term instanceof \WP_Term) {
                throw new InvalidArgumentException('Unknown event type.');
            }
            $termId = (int) $term->term_id;
        }

        $generation = $this->generation->current();
        $day = $this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('Y-m-d');
        $unfiltered = $parishId === null && $termId === null && $eventId === null;
        if ($unfiltered) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && ($cached['generation'] ?? null) === $generation && ($cached['day'] ?? null) === $day
                && isset($cached['body'], $cached['etag'], $cached['last_modified'])) {
                return ['body' => $cached['body'], 'etag' => $cached['etag'], 'last_modified' => $cached['last_modified']];
            }
        }
        $events = $this->events($parishId, $termId, $eventId);
        try {
            $body = $this->calendar->render($events);
        } catch (InvalidArgumentException $error) {
            // Stored event data the renderer refuses is our fault, not the visitor's: answer 503, not 400.
            throw new RuntimeException('A published event cannot be rendered: ' . $error->getMessage(), 0, $error);
        }
        $lastModified = 0;
        foreach ($events as $event) {
            $lastModified = max($lastModified, strtotime($event['modified']));
        }
        $result = [
            'body' => $body,
            'etag' => '"' . hash('sha256', $generation . $day . $body) . '"',
            'last_modified' => gmdate('D, d M Y H:i:s', $lastModified ?: $this->clock->now()->getTimestamp()) . ' GMT',
        ];
        if ($unfiltered && $this->generation->current() === $generation
            && ! set_transient(self::CACHE_KEY, $result + ['generation' => $generation, 'day' => $day], 60)) {
            error_log('[ADCT Parish Intake] Calendar feed cache could not be written.');
        }

        return $result;
    }

    /** @return list<array<string, mixed>> The rows IcsCalendar::render() takes. */
    private function events(?int $parishId, ?int $termId, ?int $eventId): array
    {
        $ids = $eventId === null ? $this->eventIds($parishId, $termId) : [$eventId];
        $posts = $ids === [] ? [] : get_posts([
            'post_type' => EventPostType::POST_TYPE,
            'post_status' => 'publish',
            'post__in' => $ids,
            'posts_per_page' => count($ids),
            'orderby' => $eventId === null ? 'post__in' : 'ID',
            'order' => 'ASC',
            'suppress_filters' => true,
        ]);
        if ($eventId !== null && $posts === []) {
            throw new InvalidArgumentException('Unknown event.');
        }
        $events = [];
        foreach ($posts as $post) {
            if (! in_array((int) $post->ID, $ids, true) || $post->post_status !== 'publish') {
                continue;
            }
            $meta = static fn (string $key): mixed => get_post_meta($post->ID, $key, true);
            $start = $meta('start_local');
            if (! is_string($start) || $start === '') {
                throw new RuntimeException('Published calendar event has no valid start date.');
            }
            [$end, $exdates, $rdates] = [$meta('end_local'), $meta('exdates'), $meta('rdates')];
            if (! in_array($end, ['', null], true) && ! is_string($end)
                || ! in_array($exdates, ['', null], true) && ! is_array($exdates)
                || ! in_array($rdates, ['', null], true) && ! is_array($rdates)) {
                throw new RuntimeException('Published calendar event metadata is invalid.');
            }
            $text = static fn (string $value): string => html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $events[] = [
                'id' => (int) $post->ID,
                'uid_domain' => 'adct.org.za',
                'title' => $text($post->post_title),
                // The plugin stores the description in post_content; an excerpt only fills in when there is none.
                'description' => $text(trim((string) $post->post_content) !== '' ? (string) $post->post_content : (string) $post->post_excerpt),
                'url' => esc_url_raw(get_permalink($post)),
                'modified' => ($post->post_modified_gmt !== '0000-00-00 00:00:00' ? $post->post_modified_gmt : $post->post_date_gmt) . ' UTC',
                'start' => $start,
                'end' => in_array($end, ['', null], true) ? null : $end,
                'all_day' => in_array($meta('all_day'), [true, 1, '1'], true),
                'rrule' => (string) $meta('rrule'),
                'exdates' => is_array($exdates) ? $exdates : [],
                'rdates' => is_array($rdates) ? $rdates : [],
                'cancelled' => $meta('status_flag') === 'cancelled',
            ];
        }

        return $events;
    }

    /** @return list<int> Published events with an occurrence in the rolling year, capped at MAX_EVENTS. */
    private function eventIds(?int $parishId, ?int $termId): array
    {
        global $wpdb;
        $utc = new DateTimeZone('UTC');
        $window = OccurrenceWindow::rollingTwelveMonths($this->clock->now(), new DateTimeZone('Africa/Johannesburg'));
        $where = 'o.start_utc >= %s AND o.start_utc < %s AND e.post_type = %s AND e.post_status = %s';
        $args = [
            $window->startLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
            $window->endLocal->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
            EventPostType::POST_TYPE,
            'publish',
        ];
        if ($parishId !== null) {
            $where .= ' AND o.parish_id = %d';
            $args[] = $parishId;
        }
        if ($termId !== null) {
            $where .= " AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr "
                . "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id "
                . 'WHERE tr.object_id = e.ID AND tt.taxonomy = %s AND tt.term_id = %d)';
            array_push($args, EventPostType::TAXONOMY, $termId);
        }
        $args[] = self::MAX_EVENTS + 1;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT o.event_id FROM {$wpdb->prefix}adct_pi_occurrences o "
            . "INNER JOIN {$wpdb->posts} e ON e.ID = o.event_id WHERE {$where} ORDER BY o.event_id ASC LIMIT %d",
            ...$args
        ), ARRAY_A);
        if (! is_array($rows) || $wpdb->last_error !== '') {
            throw new RuntimeException('Calendar event query failed: ' . $wpdb->last_error);
        }
        if (count($rows) > self::MAX_EVENTS) {
            throw new RuntimeException('Calendar feed exceeds its 500-event limit; use a filtered feed.');
        }

        return array_map(static fn (array $row): int => (int) $row['event_id'], $rows);
    }
}
