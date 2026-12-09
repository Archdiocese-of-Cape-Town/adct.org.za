<?php

declare(strict_types=1);

/**
 * Stand-ins for the WordPress calls src/Public makes, so the event page, listing and ICS feed run
 * without WordPress. `get_children()` records every call in `adct_test_children_queries`, so a test
 * can prove the event page never asks for an event's attachments (issue #172).
 *
 * The Public-namespace stubs read per-test globals: `adct_public_posts` (id => post),
 * `adct_public_terms` (list of WP_Term), `adct_public_object_terms` (event id => list of WP_Term),
 * `adct_public_transients`, and `adct_publishing_meta` (post id => meta key => value).
 */
namespace {

    if (! defined('OBJECT')) {
        define('OBJECT', 'OBJECT');
    }
    if (! defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }

    if (! class_exists('WP_Post', false)) {
        /** The same shape as the other suites' WP_Post, whichever loads first. */
        class WP_Post
        {
            public int $ID = 0;
            public string $post_title = '';
            public string $post_content = '';
            public string $post_excerpt = '';
            public string $post_status = 'publish';
            public string $post_type = 'adct_event';

            public function __construct(int $id = 0)
            {
                $this->ID = $id;
            }
        }
    }

    if (! class_exists('WP_Term', false)) {
        class WP_Term
        {
            public int $term_id = 0;
            public string $name = '';
            public string $slug = '';
            public int $object_id = 0;
        }
    }

    if (! class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            public function __construct(public mixed $data = null)
            {
            }

            public function get_data(): mixed
            {
                return $this->data;
            }
        }
    }

    if (! function_exists('get_children')) {
        /** Answers with the described children, so a caller that uses it gets data and the assertion fails. */
        function get_children(array $args = [], string $output = OBJECT): array
        {
            $GLOBALS['adct_test_children_queries'][] = $args;
            $parentId = (int) ($args['post_parent'] ?? 0);
            $children = [];
            foreach ($GLOBALS['adct_test_media_posts'] ?? [] as $id => $described) {
                if ($parentId > 0 && (int) ($described['post_parent'] ?? 0) === $parentId) {
                    $children[] = (object) ['ID' => (int) $id];
                }
            }

            return $children;
        }
    }

    if (! function_exists('has_post_thumbnail')) {
        function has_post_thumbnail($post = null): bool
        {
            $postId = $post instanceof WP_Post ? $post->ID : (int) $post;

            return (int) ($GLOBALS['adct_publishing_featured'][(int) $postId] ?? 0) > 0;
        }
    }

    if (! function_exists('wp_get_attachment_image_src')) {
        function wp_get_attachment_image_src(int $attachmentId, string $size = 'thumbnail', bool $icon = false): array|false
        {
            $described = $GLOBALS['adct_test_media_posts'][$attachmentId] ?? [];
            $url = (string) ($described['url'] ?? ('https://adct.org.za/wp-content/uploads/site-' . $attachmentId . '.jpg'));

            return [$url, (int) ($described['width'] ?? 1200), (int) ($described['height'] ?? 1600), false];
        }
    }

    if (! function_exists('wp_strip_all_tags')) {
        /** Strips rather than escapes, as WordPress does, so escaping tests cannot pass for the wrong reason. */
        function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
        {
            $text = strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text));

            return trim($removeBreaks ? (string) preg_replace('/[\r\n\t ]+/', ' ', $text) : $text);
        }
    }

    if (! function_exists('wp_kses_post')) {
        function wp_kses_post(string $text): string
        {
            return $text;
        }
    }

    if (! function_exists('get_permalink')) {
        /** WordPress accepts a post object as well as an id. */
        function get_permalink($post = 0, bool $leavename = false): string|false
        {
            $postId = is_object($post) ? $post->ID : (int) $post;

            return 'https://adct.org.za/events/event-' . $postId . '/';
        }
    }

    if (! function_exists('sanitize_email')) {
        function sanitize_email(string $email): string
        {
            $clean = filter_var(trim($email), FILTER_SANITIZE_EMAIL);

            return is_string($clean) ? $clean : '';
        }
    }
}

namespace ADCT\ParishIntake\Public {

    if (! function_exists('ADCT\ParishIntake\Public\home_url')) {
        function home_url(string $path = ''): string
        {
            return 'https://adct.org.za' . $path;
        }

        function rest_url(string $path = ''): string
        {
            return 'https://adct.org.za/wp-json/' . ltrim($path, '/');
        }

        /** Both WordPress call shapes: (array, url) and (key, value, url); false or null removes a key. */
        function add_query_arg(mixed ...$args): string
        {
            $params = is_array($args[0]) ? $args[0] : [$args[0] => $args[1]];
            $url = (string) ($args[is_array($args[0]) ? 1 : 2] ?? ($_SERVER['REQUEST_URI'] ?? '/'));
            [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
            parse_str($query, $existing);
            $merged = array_filter(array_merge($existing, $params), static fn ($value) => $value !== false && $value !== null);

            return $path . ($merged === [] ? '' : '?' . http_build_query($merged));
        }

        function remove_query_arg(array|string $keys, ?string $url = null): string
        {
            return add_query_arg(array_fill_keys((array) $keys, false), $url ?? ($_SERVER['REQUEST_URI'] ?? '/'));
        }

        function wp_parse_url(string $url, int $component = -1): mixed
        {
            return parse_url($url, $component);
        }

        function wp_unslash(mixed $value): mixed
        {
            return $value;
        }

        function sanitize_text_field(string $text): string
        {
            return trim(strip_tags($text));
        }

        function esc_html(mixed $text): string
        {
            return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        function esc_attr(mixed $text): string
        {
            return esc_html($text);
        }

        function esc_url(mixed $url): string
        {
            return esc_html($url);
        }

        function esc_url_raw(mixed $url): string
        {
            return (string) $url;
        }

        function absint(mixed $value): int
        {
            return abs((int) $value);
        }

        function selected(mixed $current, mixed $value, bool $echo = true): string
        {
            return (string) $current === (string) $value ? " selected='selected'" : '';
        }

        function checked(mixed $current, mixed $value, bool $echo = true): string
        {
            return (string) $current === (string) $value ? " checked='checked'" : '';
        }

        function is_wp_error(mixed $value): bool
        {
            return $value instanceof \WP_Error;
        }

        function get_post_meta(int $postId, string $key = '', bool $single = false): mixed
        {
            $meta = $GLOBALS['adct_publishing_meta'][$postId] ?? [];

            return $key === '' ? $meta : ($meta[$key] ?? '');
        }

        function get_post(int $postId): mixed
        {
            return $GLOBALS['adct_public_posts'][$postId] ?? null;
        }

        /** Published posts named by post__in, in that order. */
        function get_posts(array $args): array
        {
            $posts = [];
            foreach ($args['post__in'] ?? [] as $id) {
                $post = $GLOBALS['adct_public_posts'][$id] ?? null;
                if ($post !== null && $post->post_status === ($args['post_status'] ?? 'publish')) {
                    $posts[] = $post;
                }
            }

            return $posts;
        }

        function get_the_title(mixed $post): string
        {
            return (string) $post->post_title;
        }

        function update_meta_cache(string $type, array $ids): bool
        {
            return true;
        }

        function get_terms(array $args): array
        {
            return $GLOBALS['adct_public_terms'] ?? [];
        }

        function get_term_by(string $field, mixed $value, string $taxonomy): mixed
        {
            foreach ($GLOBALS['adct_public_terms'] ?? [] as $term) {
                if (($field === 'id' && $term->term_id === $value) || ($field === 'slug' && $term->slug === $value)) {
                    return $term;
                }
            }

            return false;
        }

        function wp_get_object_terms(array $ids, string $taxonomy, array $args = []): array
        {
            $terms = [];
            foreach ($ids as $id) {
                foreach ($GLOBALS['adct_public_object_terms'][$id] ?? [] as $term) {
                    $copy = clone $term;
                    $copy->object_id = (int) $id;
                    $terms[] = $copy;
                }
            }

            return $terms;
        }

        function get_transient(string $key): mixed
        {
            return $GLOBALS['adct_public_transients'][$key] ?? false;
        }

        function set_transient(string $key, mixed $value, int $expiration = 0): bool
        {
            $GLOBALS['adct_public_transients'][$key] = $value;

            return true;
        }
    }
}
