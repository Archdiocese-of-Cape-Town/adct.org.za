<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish\Events;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Parsing\EventTypeClassifier;
use ADCT\ParishIntake\Publish\SourceAttachment;
use ADCT\ParishIntake\Publish\SourceMaterialStore;
use RuntimeException;

/** The adct_event post type, its event-type taxonomy and meta, and the seeded default types and keywords. */
final class EventPostType
{
    public const POST_TYPE = 'adct_event';
    public const TAXONOMY = 'adct_event_type';
    public const CONTENT_VERSION_OPTION = 'adct_pi_event_content_version';
    public const SETUP_ERROR_OPTION = 'adct_pi_event_content_error';
    public const CURRENT_CONTENT_VERSION = 2;

    /** @var list<array{name: string, slug: string}> */
    public const DEFAULT_TERMS = [
        ['name' => 'Social', 'slug' => 'social'],
        ['name' => 'Spiritual', 'slug' => 'spiritual'],
        ['name' => 'Formation', 'slug' => 'formation'],
        ['name' => 'Liturgy/Mass', 'slug' => 'liturgy-mass'],
        ['name' => 'Youth', 'slug' => 'youth'],
        ['name' => 'Outreach', 'slug' => 'outreach'],
        ['name' => 'Fundraising', 'slug' => 'fundraising'],
        ['name' => 'Meeting', 'slug' => 'meeting'],
        ['name' => 'Pilgrimage', 'slug' => 'pilgrimage'],
        ['name' => 'Other', 'slug' => 'other'],
    ];

    public function register(): void
    {
        $this->registerContent();
        if ((int) get_option(self::CONTENT_VERSION_OPTION, 0) < self::CURRENT_CONTENT_VERSION) {
            try {
                $this->seed();
            } catch (RuntimeException $failure) {
                update_option(self::SETUP_ERROR_OPTION, $failure->getMessage(), false);
                error_log('[ADCT Parish Intake] Event content setup failed: ' . $failure->getMessage());
            }
        }
    }

    public function activate(): void
    {
        $this->registerContent();
        $this->seed();
    }

    public function renderSetupNotice(): void
    {
        $message = current_user_can('manage_options') ? get_option(self::SETUP_ERROR_OPTION, '') : '';
        if (is_string($message) && $message !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private function registerContent(): void
    {
        if (! post_type_exists(self::POST_TYPE)) {
            register_post_type(self::POST_TYPE, [
                'labels' => [
                    'name' => 'Events',
                    'singular_name' => 'Event',
                    'add_new_item' => 'Add New Event',
                    'edit_item' => 'Edit Event',
                    'new_item' => 'New Event',
                    'view_item' => 'View Event',
                    'search_items' => 'Search Events',
                    'not_found' => 'No events found.',
                    'not_found_in_trash' => 'No events found in Trash.',
                    'all_items' => 'All Events',
                ],
                'public' => true,
                'has_archive' => 'events',
                'rewrite' => ['slug' => 'events', 'with_front' => false],
                'show_in_rest' => true,
                'supports' => ['title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'custom-fields'],
                'taxonomies' => [self::TAXONOMY],
                'capability_type' => ['adct_event', 'adct_events'],
                'map_meta_cap' => true,
            ]);
        }

        if (! taxonomy_exists(self::TAXONOMY)) {
            register_taxonomy(self::TAXONOMY, [self::POST_TYPE], [
                'labels' => [
                    'name' => 'Event Types',
                    'singular_name' => 'Event Type',
                    'search_items' => 'Search Event Types',
                    'all_items' => 'All Event Types',
                    'parent_item' => 'Parent Event Type',
                    'parent_item_colon' => 'Parent Event Type:',
                    'edit_item' => 'Edit Event Type',
                    'update_item' => 'Update Event Type',
                    'add_new_item' => 'Add New Event Type',
                    'new_item_name' => 'New Event Type Name',
                    'menu_name' => 'Event Types',
                ],
                'public' => true,
                'hierarchical' => true,
                'show_ui' => true,
                'show_admin_column' => false,
                'show_in_rest' => true,
                'rest_base' => 'event-types',
                'capabilities' => ['assign_terms' => Capabilities::EDIT_EVENTS],
                'default_term' => ['name' => 'Other', 'slug' => 'other'],
            ]);
        }

        $id = ['type' => 'integer', 'default' => 0, 'schema' => ['minimum' => 0], 'sanitize' => 'sanitizeInteger'];
        $text = ['type' => 'string', 'default' => '', 'schema' => ['maxLength' => 16], 'sanitize' => 'sanitizeText'];
        $flag = ['type' => 'boolean', 'default' => false, 'schema' => [], 'sanitize' => 'sanitizeBoolean'];
        $dates = ['type' => 'array', 'default' => [], 'sanitize' => 'sanitizeDateList', 'schema' => [
            'items' => ['type' => 'string', 'maxLength' => 16, 'pattern' => '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$'],
            'maxItems' => 500,
        ]];
        $meta = [
            'parish_id' => $id,
            'venue_id' => $id,
            'start_local' => $text,
            'end_local' => $text,
            'all_day' => $flag,
            'rrule' => ['schema' => ['maxLength' => 512]] + $text,
            'exdates' => $dates,
            'rdates' => $dates,
            'featured' => $flag,
            'status_flag' => ['type' => 'string', 'default' => 'scheduled', 'sanitize' => 'sanitizeKey',
                'schema' => ['enum' => ['scheduled', 'cancelled', 'postponed']]],
            // Edit context only: the source link is the publishing workflow's to set.
            'source_candidate_id' => ['context' => ['edit']] + $id,
            // Never in REST: the contact is private, and promotion must go through the audited controls.
            'contact' => ['type' => 'object', 'sanitize' => 'sanitizeContact', 'rest' => false],
            SourceMaterialStore::META_KEY => ['type' => 'array', 'default' => [], 'sanitize' => 'sanitizeSourceAttachmentIds', 'rest' => false],
        ];
        $editorAccess = static fn ($allowed, $metaKey, $postId): bool => (int) $postId > 0 && current_user_can('edit_post', (int) $postId);

        foreach ($meta as $key => $field) {
            $definition = [
                'type' => $field['type'],
                'single' => true,
                'show_in_rest' => ($field['rest'] ?? true) ? ['schema' => ['type' => $field['type']] + $field['schema']
                    + (array_key_exists('default', $field) ? ['default' => $field['default']] : [])
                    + ['context' => $field['context'] ?? ['view', 'edit']]] : false,
                'sanitize_callback' => [self::class, $field['sanitize']],
                'auth_callback' => $editorAccess,
            ];
            if (array_key_exists('default', $field)) {
                $definition['default'] = $field['default'];
            }
            register_post_meta(self::POST_TYPE, $key, $definition);
        }
    }

    public static function sanitizeInteger(mixed $value): int
    {
        return is_scalar($value) && is_numeric($value) ? max(0, (int) $value) : 0;
    }

    public static function sanitizeText(mixed $value): string
    {
        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
    }

    public static function sanitizeBoolean(mixed $value): bool
    {
        return rest_sanitize_boolean($value);
    }

    public static function sanitizeKey(mixed $value): string
    {
        return is_scalar($value) ? sanitize_key((string) $value) : '';
    }

    /** @return list<string> */
    public static function sanitizeDateList(mixed $value): array
    {
        return is_array($value) ? array_values(array_map([self::class, 'sanitizeText'], $value)) : [];
    }

    /** @return array{name: string, email: string, phone: string} */
    public static function sanitizeContact(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $text = static fn (string $key): string => is_scalar($value[$key] ?? null) ? (string) $value[$key] : '';

        return [
            'name' => sanitize_text_field($text('name')),
            'email' => sanitize_email($text('email')),
            'phone' => sanitize_text_field($text('phone')),
        ];
    }

    /**
     * The promotion record runs through this on every write, even from outside the plugin:
     * unreadable entries are dropped, the rest kept.
     *
     * @return list<array<string, mixed>>
     */
    public static function sanitizeSourceAttachmentIds(mixed $value): array
    {
        $entries = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            $positive = static fn (mixed $id): bool => is_scalar($id) && is_numeric($id) && (int) $id >= 1;
            if (! is_array($entry) || ! $positive($entry['media_id'] ?? null) || ! $positive($entry['attachment_id'] ?? null)
                || ! in_array($entry['role'] ?? null, SourceAttachment::ROLES, true)
                || ! is_string($entry['original_filename'] ?? '')) {
                continue;
            }
            $entries[] = [
                'media_id' => (int) $entry['media_id'],
                'role' => $entry['role'],
                'original_filename' => sanitize_text_field($entry['original_filename'] ?? ''),
                'attachment_id' => (int) $entry['attachment_id'],
            ];
        }
        return $entries;
    }

    /** Seed the default types and their keywords, then record the content version. */
    private function seed(): void
    {
        foreach (self::DEFAULT_TERMS as $definition) {
            $term = $this->term($definition);
            if (! $term instanceof \WP_Term) {
                $result = wp_insert_term($definition['name'], self::TAXONOMY, ['slug' => $definition['slug']]);
                if (is_wp_error($result) && $result->get_error_code() !== 'term_exists') {
                    throw new RuntimeException('Could not seed the "' . $definition['name'] . '" event type: ' . $result->get_error_message());
                }
                $term = $this->term($definition);
            }
            if (! $term instanceof \WP_Term) {
                throw new RuntimeException('Could not find the "' . $definition['name'] . '" event type.');
            }
            if (! metadata_exists('term', $term->term_id, EventTypeKeywords::META_KEY)
                && ! add_term_meta($term->term_id, EventTypeKeywords::META_KEY, EventTypeClassifier::DEFAULT_KEYWORDS[$definition['slug']], true)) {
                throw new RuntimeException('Could not seed keywords for the "' . $definition['name'] . '" event type.');
            }
        }
        if (! update_option(self::CONTENT_VERSION_OPTION, self::CURRENT_CONTENT_VERSION, false)
            && (int) get_option(self::CONTENT_VERSION_OPTION, 0) < self::CURRENT_CONTENT_VERSION) {
            throw new RuntimeException('Could not save the event content version.');
        }
        flush_rewrite_rules(false);
        delete_option(self::SETUP_ERROR_OPTION);
    }

    /** @param array{name: string, slug: string} $definition */
    private function term(array $definition): ?\WP_Term
    {
        $term = get_term_by('slug', $definition['slug'], self::TAXONOMY);
        $term = $term instanceof \WP_Term ? $term : get_term_by('name', $definition['name'], self::TAXONOMY);
        return $term instanceof \WP_Term ? $term : null;
    }
}
