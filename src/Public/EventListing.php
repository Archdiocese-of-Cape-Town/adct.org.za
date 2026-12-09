<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Public;

use ADCT\ParishIntake\Core\Events\GeoDistance;
use ADCT\ParishIntake\Core\Events\IcsFeedLinks;
use ADCT\ParishIntake\Core\Events\ListingRange;
use ADCT\ParishIntake\Core\Events\ListingSelection;
use ADCT\ParishIntake\Core\Events\NearMePoint;
use ADCT\ParishIntake\Core\Events\RecurrenceSummary;
use ADCT\ParishIntake\Core\Events\SuburbResolver;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\Events\EventListingGeneration;
use ADCT\ParishIntake\Publish\Events\EventOccurrenceHooks;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** The `[adct_events]` shortcode, the `adct/events` block and their REST refresh endpoint. */
final class EventListing
{
    private const PAGE_SIZE = 20;
    private const MAX_PAGE = 100;
    /** Every query arg the listing owns; stripped from the page URL before links are built. */
    private const QUERY_KEYS = [
        'adct_page', 'adct_period', 'adct_from', 'adct_to',
        'adct_types', 'adct_parish', 'adct_deanery',
        'adct_pin', 'adct_collapse', 'adct_ics',
        'adct_lat', 'adct_lng', 'adct_radius_km', 'adct_suburb',
    ];
    private const NEAR_ME_KEYS = ['adct_lat' => 0, 'adct_lng' => 0, 'adct_radius_km' => 0, 'adct_suburb' => 0];
    /** @var list<string>|null */
    private ?array $suggestions = null;

    /** @param SuburbResolver|null $suburbs Null only in tests; a suburb request then fails loudly. */
    public function __construct(
        private ClockInterface $clock,
        private DateTimeZone $timezone,
        private string $pluginFile,
        private EventListingGeneration $generation,
        private ?SuburbResolver $suburbs = null
    ) {
    }

    public function register(): void
    {
        add_shortcode('adct_events', [$this, 'shortcode']);
        wp_register_script('adct-events-block', plugins_url('assets/events-block.js', $this->pluginFile), ['wp-blocks', 'wp-element', 'wp-server-side-render'], '1.0.0', true);
        register_block_type('adct/events', [
            'api_version' => 2,
            'editor_script' => 'adct-events-block',
            'attributes' => ['period' => ['type' => 'string', 'default' => 'upcoming']],
            'render_callback' => [$this, 'block'],
        ]);
        wp_register_script('adct-events-filters', plugins_url('assets/events-filters.js', $this->pluginFile), [], '1.1.0', true);
    }

    public function styles(): void
    {
        wp_enqueue_style('adct-events', plugins_url('assets/events.css', $this->pluginFile), [], '1.1.0');
        wp_enqueue_script('adct-events-filters');
    }

    public function registerRestRoute(): void
    {
        register_rest_route('adct-parish-intake/v1', '/events', [
            'methods' => \WP_REST_Server::READABLE,
            'permission_callback' => '__return_true',
            'callback' => [$this, 'rest'],
        ]);
    }

    public function rest(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            $base = $request->get_param('page_url');
            if (! is_string($base) || strlen($base) > 1024 || ! $this->isPublicPageUrl($base)) {
                throw new InvalidArgumentException('Enter a valid page URL.');
            }

            return new \WP_REST_Response(['html' => $this->listing(new ListingSelection($request->get_query_params()), $base)]);
        } catch (InvalidArgumentException $error) {
            return new \WP_Error('adct_invalid_filter', $error->getMessage(), ['status' => 400]);
        } catch (Throwable $error) {
            error_log('[ADCT Parish Intake] Public event REST listing failed: ' . $error->getMessage());

            return new \WP_Error('adct_listing_unavailable', 'Events are temporarily unavailable.', ['status' => 503]);
        }
    }

    private function isPublicPageUrl(string $url): bool
    {
        $page = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        $query = $page['query'] ?? '';

        return is_array($page) && is_array($home)
            && ($page['scheme'] ?? null) === ($home['scheme'] ?? null)
            && ($page['host'] ?? null) === ($home['host'] ?? null)
            && ($page['port'] ?? null) === ($home['port'] ?? null)
            && ! isset($page['user']) && ! isset($page['pass']) && ! isset($page['fragment'])
            && isset($page['path']) && str_starts_with($page['path'], '/')
            && ($query === '' || (preg_match('/\A(?:page_id|p)=([1-9][0-9]{0,9})\z/D', $query, $matches) === 1
                && (float) $matches[1] <= 2147483647));
    }

    public function invalidate(int $postId = 0): void
    {
        if (EventOccurrenceHooks::isPublishingCandidate()
            || ($postId > 0 && get_post_type($postId) !== EventPostType::POST_TYPE)) {
            return;
        }
        $this->generation->bump();
    }

    public function invalidateMeta(int|array $metaId, int $postId): void
    {
        $this->invalidate($postId);
    }

    public function invalidateTerms(int|\WP_Post $postId): void
    {
        $this->invalidate($postId instanceof \WP_Post ? (int) $postId->ID : $postId);
    }

    public function invalidateOnStatus(string $new, string $old, \WP_Post $post): void
    {
        $this->invalidateTerms($post);
    }

    public function shortcode(mixed $attributes = []): string
    {
        return $this->render(shortcode_atts(['period' => 'upcoming'], is_array($attributes) ? $attributes : [], 'adct_events'));
    }

    /** @param array<string, mixed> $attributes */
    public function block(array $attributes): string
    {
        return $this->render($attributes);
    }

    /** @param array<string, mixed> $attributes */
    private function render(array $attributes): string
    {
        try {
            $selection = new ListingSelection(wp_unslash($_GET), $attributes['period'] ?? 'upcoming');

            return $this->listing($selection, remove_query_arg(self::QUERY_KEYS));
        } catch (InvalidArgumentException $error) {
            return '<p role="alert">' . esc_html($error->getMessage()) . '</p>';
        } catch (Throwable $error) {
            error_log('[ADCT Parish Intake] Public event listing failed: ' . $error->getMessage());

            return '<p role="alert">Events are temporarily unavailable. Please try again later.</p>';
        }
    }

    private function listing(ListingSelection $selection, string $base): string
    {
        $range = new ListingRange($selection->period, $selection->from, $selection->through, $this->clock->now(), $this->timezone);
        $types = get_terms(['taxonomy' => EventPostType::TAXONOMY, 'hide_empty' => false]);
        if (is_wp_error($types) || ! is_array($types)) {
            throw new RuntimeException('The event types could not be loaded.');
        }
        $parishes = $this->options('adct_pi_parishes');
        $deaneries = $this->options('adct_pi_deaneries');
        $typeIds = array_map(static fn (\WP_Term $term): int => (int) $term->term_id, $types);
        if ($selection->types !== [] && array_diff($selection->types, $typeIds) !== []) {
            throw new InvalidArgumentException('Choose an available event type.');
        }
        if ($selection->parish !== null && ! isset($parishes[$selection->parish])) {
            throw new InvalidArgumentException('Choose an available parish.');
        }
        if ($selection->deanery !== null && ! isset($deaneries[$selection->deanery])) {
            throw new InvalidArgumentException('Choose an available deanery.');
        }
        $nearMe = $this->nearMePoint($selection);

        return $this->renderResults($selection, $this->rows($range, $selection, $nearMe), $types, $parishes, $deaneries, $base, $nearMe);
    }

    /**
     * The point to sort from, or null. A typed suburb wins over browser coordinates, because the
     * script drops the suburb when it sets coordinates, so both are present only when the visitor
     * typed a suburb after sharing a location. Suburbs resolve against our own places (ADR 0020),
     * and an unknown one is reported rather than silently ignored.
     */
    private function nearMePoint(ListingSelection $selection): ?NearMePoint
    {
        $radiusKm = $selection->radiusKm ?? NearMePoint::DEFAULT_RADIUS_KM;
        if ($selection->suburb === null) {
            return $selection->hasNearMePoint()
                ? NearMePoint::fromBrowserLocation((float) $selection->latitude, (float) $selection->longitude, $radiusKm)
                : null;
        }
        if ($this->suburbs === null) {
            throw new RuntimeException('The suburb lookup is not available.');
        }

        return $this->suburbs->resolve($selection->suburb, $radiusKm) ?? throw new InvalidArgumentException(
            'We do not have a location for that suburb. Choose one from the list, or use the Near me button instead.'
        );
    }

    /** The `page_id` or `p` of the page holding the listing, so the plain GET form posts back to it. */
    private function pageIdentityInputs(string $base): string
    {
        $baseQuery = wp_parse_url($base, PHP_URL_QUERY);
        if (! is_string($baseQuery)) {
            return '';
        }
        parse_str($baseQuery, $pageQuery);
        $html = '';
        foreach (['page_id', 'p'] as $key) {
            if (isset($pageQuery[$key]) && is_scalar($pageQuery[$key]) && (int) $pageQuery[$key] > 0) {
                $html .= self::hidden($key, (string) absint($pageQuery[$key]));
            }
        }

        return $html;
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
    }

    /**
     * The opt-in "Near me" controls, inside the filter form so the suburb box and the radius are
     * submitted with it. The browser asks for a location only when the button is pressed (ADR 0020).
     */
    private function nearMeControls(ListingSelection $selection, ?NearMePoint $nearMe, string $base): string
    {
        $html = '<section class="adct-nearme" aria-labelledby="adct-nearme-heading">'
            . '<h2 id="adct-nearme-heading">Find events near me</h2>'
            . '<p class="adct-nearme__note">We only use your location to sort this list. '
            . 'Nothing is saved, and the page is not shared with anyone.</p>';
        if ($nearMe === null) {
            $html .= '<button type="button" class="adct-nearme__button" data-adct-nearme-button>Use my location</button>';
        } else {
            $byDate = add_query_arg(array_diff_key($selection->query(), self::NEAR_ME_KEYS), $base);
            $html .= '<p class="adct-nearme__active">Sorted by distance from <strong>'
                . esc_html($nearMe->describe()) . '</strong>. '
                . '<a href="' . esc_url($byDate) . '">Show all events by date instead</a></p>';
        }
        $html .= '<p class="adct-nearme__fallback" data-adct-nearme-fallback ' . ($nearMe === null ? ' hidden' : '') . '>'
            . '<label for="adct-suburb">Or type your suburb</label>'
            // Disabled while hidden, so filter submits do not carry an empty adct_suburb; events-filters.js enables it.
            . '<input id="adct-suburb" name="adct_suburb" type="text" maxlength="100" ' . ($nearMe === null ? 'disabled ' : '')
            . 'list="adct-suburb-options" autocomplete="address-level2" '
            . 'value="' . esc_attr($selection->suburb ?? '') . '">'
            . '<datalist id="adct-suburb-options">';
        foreach ($this->suburbSuggestions() as $name) {
            $html .= '<option value="' . esc_attr($name) . '"></option>';
        }
        $html .= '</datalist><button type="submit" class="adct-nearme__suburb">Sort by this suburb</button></p></section>';
        if ($nearMe === null) {
            return $html;
        }
        $radius = $selection->radiusKm ?? NearMePoint::DEFAULT_RADIUS_KM;
        $html .= '<p class="adct-nearme__radius"><label for="adct-radius">How far are you willing to travel?</label>'
            . '<select id="adct-radius" name="adct_radius_km">';
        foreach (NearMePoint::RADIUS_CHOICES_KM as $choice) {
            $html .= '<option value="' . esc_attr(ListingSelection::formatNumber($choice)) . '"'
                . ($choice === $radius ? ' selected="selected"' : '') . '>'
                . esc_html(NearMePoint::radiusLabel($choice)) . '</option>';
        }

        return $html . '</select></p>';
    }

    /** @return list<string> Suburb names to suggest; empty when the lookup fails, so the listing still renders. */
    private function suburbSuggestions(): array
    {
        try {
            return $this->suggestions ??= $this->suburbs?->suggestions() ?? [];
        } catch (Throwable $error) {
            error_log('[ADCT Parish Intake] Suburb suggestions unavailable: ' . $error->getMessage());

            return $this->suggestions = [];
        }
    }

    /** @param array{rows: list<array<string, mixed>>, more: bool} $result */
    private function renderResults(ListingSelection $selection, array $result, array $types, array $parishes, array $deaneries, string $base, ?NearMePoint $nearMe): string
    {
        $html = '<section class="adct-events" aria-label="Upcoming events" data-endpoint="'
            . esc_url(rest_url('adct-parish-intake/v1/events')) . '">'
            . '<form method="get" class="adct-events__filters">'
            . $this->pageIdentityInputs($base);
        if ($selection->suburb === null && $selection->hasNearMePoint()) {
            // Keeps a browser-location sort when another filter changes; the radius select carries the radius.
            $html .= self::hidden('adct_lat', ListingSelection::formatNumber((float) $selection->latitude))
                . self::hidden('adct_lng', ListingSelection::formatNumber((float) $selection->longitude));
        }
        $html .= '<label for="adct-period">Show events</label><select id="adct-period" name="adct_period">';
        foreach (['upcoming' => 'All upcoming', 'week' => 'This week', 'month' => 'This month', 'range' => 'Date range'] as $key => $label) {
            $html .= '<option value="' . esc_attr($key) . '"' . selected($selection->period, $key, false) . '>' . esc_html($label) . '</option>';
        }
        $html .= '</select><label for="adct-from">From</label>'
            . '<input id="adct-from" type="date" name="adct_from" value="' . esc_attr($selection->from) . '">'
            . '<label for="adct-to">Through</label>'
            . '<input id="adct-to" type="date" name="adct_to" value="' . esc_attr($selection->through) . '">'
            . '<label for="adct-types">Event types (choose several with Ctrl or Command)</label>'
            . '<select id="adct-types" name="adct_types[]" multiple size="5">';
        foreach ($types as $type) {
            $id = (int) $type->term_id;
            $html .= '<option value="' . esc_attr((string) $id) . '"'
                . (in_array($id, $selection->types, true) ? ' selected="selected"' : '')
                . '>' . esc_html($type->name) . '</option>';
        }
        foreach (['deanery' => [$deaneries, 'All deaneries', 'Deanery'], 'parish' => [$parishes, 'All parishes', 'Parish']] as $field => [$choices, $all, $title]) {
            $html .= '</select><label for="adct-' . $field . '">' . $title . '</label>'
                . '<select id="adct-' . $field . '" name="adct_' . $field . '"><option value="">' . $all . '</option>';
            foreach ($choices as $id => $name) {
                $html .= '<option value="' . esc_attr((string) $id) . '"' . selected($selection->{$field}, $id, false) . '>' . esc_html($name) . '</option>';
            }
        }
        $html .= '</select><label><input type="checkbox" name="adct_collapse" value="1"'
            . checked($selection->collapse, true, false) . '> Show only the next date of each recurring event</label>'
            . '<label><input type="checkbox" name="adct_pin" value="1"'
            . checked($selection->pin, true, false) . '> Show featured events first</label>'
            . '<button type="submit">Apply filters</button>'
            . $this->nearMeControls($selection, $nearMe, $base) . '</form>';

        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $visible = [];
        foreach ($result['rows'] as $row) {
            $post = get_post((int) $row['event_id']);
            // Cached rows are rechecked against the live post status.
            if ($post instanceof \WP_Post && $post->post_type === EventPostType::POST_TYPE
                && $post->post_status === 'publish' && (string) $row['start_utc'] >= $now) {
                $visible[] = [$row, $post];
            }
        }
        $html .= '<p class="adct-events__status" tabindex="-1">Showing ' . count($visible) . ' matching events on this page'
            . ($nearMe === null ? '.' : ', closest to ' . esc_html($nearMe->describe()) . ' first. Turn Near me off to see them by date instead.')
            . '</p>' . $this->subscribe($selection, $parishes, $types);

        $eventIds = array_values(array_unique(array_map(static fn (array $item): int => (int) $item[0]['event_id'], $visible)));
        if ($eventIds !== []) {
            update_meta_cache('post', $eventIds);
        }
        $typeNames = $this->typeNames($eventIds);
        $venueIds = array_map(static fn (array $item): int => (int) get_post_meta($item[1]->ID, 'venue_id', true), $visible);
        $venueNames = $this->venueNames(array_values(array_unique(array_filter($venueIds, static fn (int $id): bool => $id > 0))));
        $utc = new DateTimeZone('UTC');
        $day = '';
        foreach ($visible as $index => [$row, $post]) {
            $date = (string) $row['start_local_date'];
            if ($day !== $date) {
                $html .= ($day !== '' ? '</ul></div>' : '') . '<div class="adct-events__day"><h2><time datetime="' . esc_attr($date) . '">'
                    . esc_html((new DateTimeImmutable($date, $this->timezone))->format('l j F Y')) . '</time></h2><ul class="adct-events__cards">';
                $day = $date;
            }
            $start = (new DateTimeImmutable((string) $row['start_utc'], $utc))->setTimezone($this->timezone);
            $timeLabel = in_array(get_post_meta($post->ID, 'all_day', true), [true, '1', 1], true) ? 'All day' : $start->format('H:i');
            if ($timeLabel !== 'All day' && ! empty($row['end_utc'])) {
                $timeLabel .= ' - ' . (new DateTimeImmutable((string) $row['end_utc'], $utc))->setTimezone($this->timezone)->format('H:i');
            }
            $featured = in_array(get_post_meta($post->ID, 'featured', true), [true, '1', 1], true);
            $rrule = get_post_meta($post->ID, 'rrule', true);
            $recurring = is_string($rrule) && $rrule !== '';
            $html .= '<li class="adct-events__card' . ($featured ? ' adct-events__card--featured' : '') . ($recurring ? ' adct-events__card--recurring' : '')
                . '"><h3><a href="' . esc_url(get_permalink($post)) . '">' . esc_html(get_the_title($post)) . '</a></h3>'
                . '<p><time datetime="' . esc_attr($start->format('Y-m-d\TH:iP')) . '">' . esc_html($timeLabel) . '</time></p>';
            if ($recurring) {
                $html .= '<p class="adct-events__recurrence">'
                    . esc_html(RecurrenceSummary::describe($rrule) . ($selection->collapse ? ' - next: ' . $start->format('j M') : '')) . '</p>';
            }
            foreach ([(string) ($row['parish_name'] ?? ''), $venueNames[$venueIds[$index]] ?? ''] as $place) {
                $html .= $place !== '' ? '<p>' . esc_html($place) . '</p>' : '';
            }
            if ($nearMe !== null && is_numeric($row['distance_km'] ?? null)) {
                $html .= '<p class="adct-events__distance">' . esc_html(GeoDistance::formatKilometres((float) $row['distance_km'])) . '</p>';
            }
            foreach ([$typeNames[(int) $post->ID] ?? '', $recurring ? 'Recurring' : '', $featured ? 'Featured' : ''] as $badge) {
                $html .= $badge !== '' ? '<span class="adct-events__badge">' . esc_html($badge) . '</span> ' : '';
            }
            if ((int) $row['is_cancelled'] === 1) {
                $html .= '<span class="adct-events__badge">Cancelled</span>';
            } elseif (get_post_meta($post->ID, 'status_flag', true) === 'postponed') {
                $html .= '<span class="adct-events__badge">Postponed</span>';
            }
            $html .= '</li>';
        }
        $html .= $day !== '' ? '</ul></div>' : '<p>No upcoming events found for these dates.</p>';

        $html .= '<nav aria-label="Event pages">';
        if ($selection->page > 1) {
            $html .= '<a href="' . esc_url(add_query_arg($selection->query($selection->page - 1), $base)) . '">Previous page</a> ';
        }
        if ($result['more'] && $selection->page < self::MAX_PAGE) {
            $html .= '<a href="' . esc_url(add_query_arg($selection->query($selection->page + 1), $base)) . '">More events</a>';
        } elseif ($result['more']) {
            $html .= '<p>Narrow the date range to see more events.</p>';
        }

        return $html . '</nav></section>';
    }

    /** Subscribe links for the feeds matching the filters; several selected types get one feed each. */
    private function subscribe(ListingSelection $selection, array $parishes, array $types): string
    {
        $catalogue = [];
        foreach ($types as $type) {
            $catalogue[(int) $type->term_id] = ['name' => $type->name, 'slug' => $type->slug];
        }
        $links = (new IcsFeedLinks($catalogue))->links(
            $selection->parish,
            $selection->parish === null ? null : ($parishes[$selection->parish] ?? null),
            $selection->types
        );
        $html = '<nav class="adct-events__subscribe" aria-label="Subscribe to a calendar">';
        foreach ($links as $link) {
            $url = IcsFeed::url($link['parish'], $link['type']);
            $html .= '<a class="adct-events__subscribe-link" href="' . esc_url($url) . '">' . esc_html($link['label']) . '</a> '
                . '<a class="adct-events__subscribe-webcal" href="' . esc_url(IcsFeedLinks::webcal($url)) . '">Add to calendar app</a> ';
        }

        return $html . '</nav>';
    }

    /** @return array<int, string> Active parishes or deaneries, id => name. */
    private function options(string $suffix): array
    {
        global $wpdb;

        return $this->names("SELECT id, name FROM {$wpdb->prefix}{$suffix} WHERE status = 'active' ORDER BY name ASC LIMIT 500", 'The public event directory could not be loaded: ');
    }

    /** @return array<int, string> id => name from an `id, name` query. */
    private function names(string $sql, string $failure): array
    {
        return array_column(array_map(static fn (array $row): array => [(int) $row['id'], (string) $row['name']], $this->results($sql, $failure)), 1, 0);
    }

    /** @return list<array<string, mixed>> */
    private function results(string $sql, string $failure): array
    {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (! is_array($rows) || $wpdb->last_error !== '') {
            throw new RuntimeException($failure . $wpdb->last_error);
        }

        return $rows;
    }

    /**
     * The haversine distance in km from the visitor to an occurrence, valid on MySQL 8 and MariaDB
     * 10.11. Its three `%f` are NearMePoint::distanceArguments(); the radius matches GeoDistance.
     */
    private function distanceSql(): string
    {
        return '(6371.0088 * 2 * ASIN(LEAST(1, SQRT('
            . 'POWER(SIN(RADIANS(o.latitude - %f) / 2), 2) + COS(RADIANS(%f)) * COS(RADIANS(o.latitude))'
            . ' * POWER(SIN(RADIANS(o.longitude - %f) / 2), 2)))))';
    }

    /** @return array{rows: list<array<string, mixed>>, more: bool} */
    private function rows(ListingRange $range, ListingSelection $selection, ?NearMePoint $nearMe): array
    {
        global $wpdb;
        $utc = new DateTimeZone('UTC');
        $now = $this->clock->now()->setTimezone($utc)->format('Y-m-d H:i:00');
        $from = max($range->from->setTimezone($utc)->format('Y-m-d H:i:s'), $now);
        $end = $range->through->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        // Only the preset, unfiltered pages are cached: a bounded key set (ADR: no unbounded transients).
        $cacheable = $selection->period !== 'range' && $selection->types === [] && $selection->parish === null
            && $selection->deanery === null && $nearMe === null;
        $generation = '';
        $key = 'adct_pi_list_v3_' . $selection->period . '_' . $selection->page . '_' . (int) $selection->collapse . (int) $selection->pin;
        if ($cacheable) {
            $generation = $this->generation->current();
            $cached = get_transient($key);
            if (is_array($cached) && ($cached['generation'] ?? null) === $generation && ($cached['from'] ?? null) === $from
                && ($cached['end'] ?? null) === $end && isset($cached['rows'], $cached['more'])) {
                return ['rows' => $cached['rows'], 'more' => $cached['more']];
            }
        }

        $table = $wpdb->prefix . 'adct_pi_occurrences';
        $where = '';
        $joins = '';
        $order = 'o.start_utc ASC, o.id ASC';
        // prepare() pairs arguments with placeholders in textual order, so the SELECT's distance comes first.
        $args = $nearMe?->distanceArguments() ?? [];
        array_push($args, EventPostType::POST_TYPE, 'publish', $from, $end);
        if ($selection->collapse) {
            $joins .= " LEFT JOIN {$wpdb->postmeta} rm ON rm.post_id = o.event_id AND rm.meta_key = 'rrule'";
            $where .= " AND (rm.meta_value IS NULL OR rm.meta_value = '' OR NOT EXISTS "
                . "(SELECT 1 FROM {$table} earlier WHERE earlier.event_id = o.event_id "
                . "AND earlier.start_utc >= %s AND (earlier.start_utc < o.start_utc "
                . "OR (earlier.start_utc = o.start_utc AND earlier.id < o.id))))";
            $args[] = $from;
        }
        if ($selection->pin) {
            $joins .= " LEFT JOIN {$wpdb->postmeta} fm ON fm.post_id = o.event_id AND fm.meta_key = 'featured'";
            $order = "CASE WHEN fm.meta_value = '1' THEN 0 ELSE 1 END, " . $order;
        }
        if ($selection->parish !== null) {
            $where .= ' AND o.parish_id = %d';
            $args[] = $selection->parish;
        }
        if ($selection->deanery !== null) {
            $where .= ' AND p.deanery_id = %d';
            $args[] = $selection->deanery;
        }
        if ($selection->types !== []) {
            $placeholders = implode(', ', array_fill(0, count($selection->types), '%d'));
            $where .= " AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr "
                . "INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id "
                . "WHERE tr.object_id = o.event_id AND tt.taxonomy = %s AND tt.term_id IN ({$placeholders}))";
            array_push($args, EventPostType::TAXONOMY, ...$selection->types);
        }
        $select = 'o.event_id, o.start_utc, o.end_utc, o.start_local_date, o.is_cancelled, p.name AS parish_name ';
        if ($nearMe !== null) {
            // Unpinned occurrences are left out, and the radius is a real filter. Arguments follow the
            // placeholders: SELECT (seeded above), WHERE, ORDER BY, then LIMIT/OFFSET.
            $where .= ' AND o.latitude IS NOT NULL AND o.longitude IS NOT NULL AND ' . $this->distanceSql() . ' <= %f';
            array_push($args, ...$nearMe->distanceArguments());
            $args[] = $nearMe->radiusKm;
            $select .= ', ' . $this->distanceSql() . ' AS distance_km ';
            $order = $this->distanceSql() . ' ASC, o.start_utc ASC, o.id ASC';
            array_push($args, ...$nearMe->distanceArguments());
        }
        array_push($args, self::PAGE_SIZE + 1, ($selection->page - 1) * self::PAGE_SIZE);
        $rows = $this->results($wpdb->prepare(
            "SELECT {$select}"
            . "FROM {$table} o INNER JOIN {$wpdb->posts} e ON e.ID = o.event_id AND e.post_type = %s AND e.post_status = %s "
            . "LEFT JOIN {$wpdb->prefix}adct_pi_parishes p ON p.id = o.parish_id {$joins} "
            . "WHERE o.start_utc >= %s AND o.start_utc < %s {$where} "
            . "ORDER BY {$order} LIMIT %d OFFSET %d",
            ...$args
        ), 'The event occurrence query failed: ');
        $result = ['rows' => array_slice($rows, 0, self::PAGE_SIZE), 'more' => count($rows) > self::PAGE_SIZE];
        if ($cacheable && $this->generation->current() === $generation
            && ! set_transient($key, $result + ['generation' => $generation, 'from' => $from, 'end' => $end], 60)) {
            error_log('[ADCT Parish Intake] Public event listing cache could not be written.');
        }

        return $result;
    }

    /** @param list<int> $ids */
    private function venueNames(array $ids): array
    {
        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        return $ids === [] ? [] : $this->names(
            $wpdb->prepare("SELECT id, name FROM {$wpdb->prefix}adct_pi_venues WHERE id IN ({$placeholders})", ...$ids),
            'The event venue query failed: '
        );
    }

    /** @return array<int, string> The first event type name per event. */
    private function typeNames(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $terms = wp_get_object_terms($eventIds, EventPostType::TAXONOMY, ['orderby' => 'term_id', 'order' => 'ASC', 'fields' => 'all_with_object_id']);
        if (is_wp_error($terms) || ! is_array($terms)) {
            throw new RuntimeException('The public event types could not be loaded.');
        }
        $names = [];
        foreach ($terms as $term) {
            if ($term instanceof \WP_Term && ! isset($names[(int) $term->object_id])) {
                $names[(int) $term->object_id] = $term->name;
            }
        }

        return $names;
    }
}
