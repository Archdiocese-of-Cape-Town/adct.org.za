<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Public;

use ADCT\ParishIntake\Core\Events\EventPresentation;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use ADCT\ParishIntake\Publish\Events\Occurrences;
use ADCT\ParishIntake\Publish\SourceAttachment;
use ADCT\ParishIntake\Publish\SourceMaterialStoreInterface;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\VenueRepository;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WP_Post;

/** The single event page: visibility guard, template fallback and the view the template renders. */
final class EventPage
{
    private const MAX_NEXT_DATES = 5;

    /** The words a publisher chose when promoting each file (issue #172). */
    private const ROLE_LABELS = [
        SourceAttachment::ROLE_POSTER => 'Poster',
        SourceAttachment::ROLE_BULLETIN => 'Bulletin',
        SourceAttachment::ROLE_DOCUMENT => 'Document',
    ];

    private const STATUS = [
        'cancelled' => ['Cancelled', 'is-cancelled', 'https://schema.org/EventCancelled'],
        'postponed' => ['Postponed', 'is-postponed', 'https://schema.org/EventPostponed'],
        '' => ['', 'is-scheduled', 'https://schema.org/EventScheduled'],
    ];

    public function __construct(
        private ClockInterface $clock,
        private DateTimeZone $timezone,
        private ParishRepository $parishes,
        private VenueRepository $venues,
        private Occurrences $occurrences,
        private string $pluginFile,
        private ?SourceMaterialStoreInterface $sourceMaterial = null
    ) {
    }

    public function register(): void
    {
        add_action('template_redirect', [$this, 'guardVisibility'], 0);
        add_filter('single_template', [$this, 'filterTemplate'], 10, 1);
    }

    public function filterTemplate(string $template): string
    {
        $post = is_singular(EventPostType::POST_TYPE) ? get_queried_object() : null;
        if (! $post instanceof WP_Post || $post->post_type !== EventPostType::POST_TYPE
            || ($post->post_status !== 'publish' && ! is_preview())) {
            return $template;
        }
        $themeTemplate = locate_template(['single-adct_event.php']);
        if (is_string($themeTemplate) && $themeTemplate !== '') {
            return $themeTemplate;
        }
        $pluginTemplate = plugin_dir_path($this->pluginFile) . 'templates/single-adct_event.php';

        return is_file($pluginTemplate) ? $pluginTemplate : $template;
    }

    public function guardVisibility(): void
    {
        $post = is_singular(EventPostType::POST_TYPE) && ! is_preview() ? get_queried_object() : null;
        if (! $post instanceof WP_Post || $post->post_type !== EventPostType::POST_TYPE || $post->post_status === 'publish') {
            return;
        }
        global $wp_query;
        if ($wp_query instanceof \WP_Query) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();
    }

    public function viewCurrentPost(): array
    {
        $post = get_queried_object();
        if (! $post instanceof WP_Post) {
            throw new RuntimeException('The current event page has no post.');
        }

        return $this->viewForPost($post);
    }

    /** @return array<string, mixed> The keys templates/single-adct_event.php reads. */
    public function viewForPost(WP_Post $post): array
    {
        if ($post->post_type !== EventPostType::POST_TYPE) {
            throw new RuntimeException('The event page can only render event posts.');
        }
        $id = (int) $post->ID;
        $start = $this->localDateTime($this->metaText($id, 'start_local'));
        $endRaw = $this->metaText($id, 'end_local');
        $end = $endRaw === '' ? null : $this->localDateTime($endRaw);
        $allDay = in_array(get_post_meta($id, 'all_day', true), [true, 1, '1'], true);
        $rrule = $this->metaText($id, 'rrule');
        $status = self::STATUS[$this->metaText($id, 'status_flag')] ?? self::STATUS[''];
        $description = (string) ($post->post_content ?? '');
        if (trim($description) === '') {
            $description = (string) ($post->post_excerpt ?? '');
        }
        $parishId = $this->metaId($id, 'parish_id');
        $venueId = $this->metaId($id, 'venue_id');
        $parish = $this->parishData($parishId);
        $venue = $this->venueData($venueId);
        $address = $venue['address'] !== '' ? $venue['address'] : $parish['address'];
        $mapUrl = $this->mapUrl($parish, $venue, $parishId, $venueId);
        $poster = $this->poster($post);
        $sourceMaterial = $this->sourceMaterial($post, $poster);
        $repeats = $this->metaList($id, 'exdates') !== [] || $this->metaList($id, 'rdates') !== [];
        $local = $start->setTimezone($this->timezone);
        $view = [
            'title' => wp_strip_all_tags((string) $post->post_title),
            'description_html' => wp_kses_post($description),
            'description_text' => trim(wp_strip_all_tags($description)),
            'date_iso' => $local->format('c'),
            'date_label' => $local->format('l j F Y'),
            'time_label' => $allDay ? 'All day'
                : $local->format('H:i') . ($end === null ? '' : ' – ' . $end->setTimezone($this->timezone)->format('H:i')),
            'recurrence_phrase' => EventPresentation::recurrencePhrase($rrule === '' ? null : $rrule),
            'next_dates' => $rrule === '' ? [] : $this->nextDates($id, $allDay),
            'parish' => $parish,
            'venue' => $venue,
            'map_url' => $mapUrl,
            'contact' => $this->contactData($id),
            'poster' => $poster,
            'source_material' => $sourceMaterial['items'],
            'source_material_has_poster' => $sourceMaterial['has_poster'],
            'calendar_url' => IcsFeed::url(null, null, $id),
            // Google cannot express exception or extra dates, so a link would show the wrong series.
            'google_calendar_url' => $rrule !== '' && $repeats ? null : EventPresentation::googleCalendarUrl(
                wp_strip_all_tags((string) $post->post_title),
                wp_strip_all_tags($description),
                $address,
                $start,
                $end,
                $allDay,
                $rrule === '' ? null : $rrule
            ),
            'json_ld' => null,
            'status_banner' => $status[0],
            'status_class' => $status[1],
        ];
        $view['json_ld'] = $this->jsonLd($post, $view, $start, $end, $allDay, $status[2]);

        return $view;
    }

    /** @return array{name: string, address: string, website: string, phone: string} */
    private function parishData(?int $parishId): array
    {
        $parish = $parishId === null ? null : $this->parishes->findWithRelations($parishId);
        $field = static fn (string $key): string => trim((string) ($parish[$key] ?? ''));

        return [
            'name' => $field('name'),
            'address' => $this->joinAddress($field('address'), $field('suburb')),
            'website' => $field('website'),
            'phone' => $field('phone'),
        ];
    }

    /** @return array{name: string, address: string, suburb: string, latitude: float|null, longitude: float|null} */
    private function venueData(?int $venueId): array
    {
        $venue = $venueId === null ? null : $this->venues->findVenue($venueId);

        return [
            'name' => trim($venue?->name ?? ''),
            'address' => trim($venue?->address ?? ''),
            'suburb' => trim($venue?->suburb ?? ''),
            'latitude' => $venue?->latitude,
            'longitude' => $venue?->longitude,
        ];
    }

    /** @return array{name: string, email: string, phone: string} */
    private function contactData(int $postId): array
    {
        $contact = get_post_meta($postId, 'contact', true);
        $contact = is_array($contact) ? $contact : [];

        return [
            'name' => trim(sanitize_text_field((string) ($contact['name'] ?? ''))),
            'email' => trim(sanitize_email((string) ($contact['email'] ?? ''))),
            'phone' => trim(sanitize_text_field((string) ($contact['phone'] ?? ''))),
        ];
    }

    /** @return list<string> */
    private function metaList(int $postId, string $metaKey): array
    {
        $value = get_post_meta($postId, $metaKey, true);

        return is_array($value)
            ? array_values(array_filter(array_map(static fn (mixed $item): string => trim((string) $item), $value), static fn (string $item): bool => $item !== ''))
            : [];
    }

    private function mapUrl(array $parish, array $venue, ?int $parishId, ?int $venueId): ?string
    {
        if ($venue['latitude'] !== null && $venue['longitude'] !== null) {
            return EventPresentation::mapUrl($venue['latitude'], $venue['longitude'], $venue['address']);
        }
        if ($venue['address'] !== '') {
            return EventPresentation::mapUrl(null, null, $venue['address']);
        }
        $coordinates = $this->occurrences->locationForEvent($parishId, $venueId);

        return EventPresentation::mapUrl($coordinates['latitude'], $coordinates['longitude'], $parish['address']);
    }

    /** @return list<array{label: string, datetime: string}> */
    private function nextDates(int $postId, bool $allDay): array
    {
        $dates = [];
        foreach ($this->occurrences->upcomingForEvent($postId, $this->clock->now(), self::MAX_NEXT_DATES) as $row) {
            $local = (new DateTimeImmutable((string) $row['start_utc'], new DateTimeZone('UTC')))->setTimezone($this->timezone);
            $dates[] = [
                'label' => $local->format($allDay ? 'l j F Y' : 'l j F Y H:i'),
                'datetime' => $local->format($allDay ? 'Y-m-d' : 'Y-m-d\TH:iP'),
            ];
        }

        return $dates;
    }

    /** @return array<string, mixed> schema.org Event, from the view's parish, venue, map and poster */
    private function jsonLd(WP_Post $post, array $view, DateTimeImmutable $start, ?DateTimeImmutable $end, bool $allDay, string $eventStatus): array
    {
        [$parish, $venue, $poster] = [$view['parish'], $view['venue'], $view['poster']];
        $format = $allDay ? 'Y-m-d' : 'c';
        $json = [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => trim((string) $post->post_title),
            'description' => $view['description_text'],
            'url' => get_permalink($post),
            'startDate' => $start->setTimezone($this->timezone)->format($format),
            'eventStatus' => $eventStatus,
            'isAccessibleForFree' => true,
        ];
        if ($end !== null) {
            $json['endDate'] = ($allDay ? $end->modify('+1 day') : $end)->setTimezone($this->timezone)->format($format);
        }
        if ($poster !== null) {
            $json['image'] = [$poster['url']];
        }
        $name = $venue['name'] !== '' ? $venue['name'] : $parish['name'];
        $address = $venue['address'] !== '' ? $venue['address'] : $parish['address'];
        if ($name !== '' || $address !== '') {
            $json['location'] = array_filter([
                '@type' => 'Place',
                'name' => $name,
                'address' => $address === '' ? null
                    : ['@type' => 'PostalAddress', 'streetAddress' => $address, 'addressCountry' => 'ZA'],
                'url' => $view['map_url'],
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
        }
        if ($parish['name'] !== '') {
            $json['organizer'] = array_filter(
                ['@type' => 'Organization', 'name' => $parish['name'], 'url' => $parish['website']],
                static fn (string $value): bool => $value !== ''
            );
        }

        return $json;
    }

    /** @return array{url: string, width: int, height: int, alt: string}|null */
    private function poster(WP_Post $post): ?array
    {
        if (! has_post_thumbnail($post)) {
            return null;
        }
        $thumbnailId = get_post_thumbnail_id($post);
        $image = is_int($thumbnailId) && $thumbnailId > 0 ? wp_get_attachment_image_src($thumbnailId, 'full') : false;
        if (! is_array($image) || ! isset($image[0], $image[1], $image[2])) {
            return null;
        }

        return [
            'url' => (string) $image[0],
            'width' => (int) $image[1],
            'height' => (int) $image[2],
            'alt' => trim((string) get_post_meta($thumbnailId, '_wp_attachment_image_alt', true)),
        ];
    }

    /**
     * Promoted material, read only from the ordered post meta via forEvent(): a broad get_children()
     * would publish files nobody chose to promote (issue #172).
     *
     * @return array{items: list<array{role: string, role_label: string, filename: string, url: string, media_id: int}>, has_poster: bool}
     */
    private function sourceMaterial(WP_Post $post, ?array $poster): array
    {
        $items = [];
        $hasPoster = false;
        foreach ($this->sourceMaterial?->forEvent((int) $post->ID) ?? [] as $source) {
            $isPoster = $source->role === SourceAttachment::ROLE_POSTER;
            $hasPoster = $hasPoster || $isPoster;
            // The poster already has its own figure; do not list it twice.
            if ($isPoster && $poster !== null && (int) get_post_thumbnail_id($post) === $source->mediaId) {
                continue;
            }
            $url = wp_get_attachment_url($source->mediaId);
            if (! is_string($url) || $url === '') {
                continue;
            }
            $items[] = [
                'role' => $source->role,
                'role_label' => self::ROLE_LABELS[$source->role] ?? 'File',
                'filename' => $source->originalFilename, // Parish-supplied: escaped on render.
                'url' => $url,
                'media_id' => $source->mediaId,
            ];
        }

        return ['items' => $items, 'has_poster' => $hasPoster];
    }

    private function metaText(int $postId, string $metaKey): string
    {
        $value = get_post_meta($postId, $metaKey, true);

        return is_string($value) ? trim($value) : '';
    }

    private function metaId(int $postId, string $metaKey): ?int
    {
        $value = get_post_meta($postId, $metaKey, true);
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/\A[1-9][0-9]*\z/', $value) === 1 ? (int) $value : null;
    }

    private function localDateTime(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new RuntimeException('The event start/end metadata is invalid.');
        }

        return $date;
    }

    private function joinAddress(string ...$parts): string
    {
        return implode(', ', array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }
}
