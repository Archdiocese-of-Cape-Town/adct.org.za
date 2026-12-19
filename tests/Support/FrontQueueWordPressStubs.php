<?php

declare(strict_types=1);

/**
 * The front-end approval queue's WordPress doubles in Review\Approval, driven by the `adct_front_*` globals.
 * ReviewWordPressStubs forwards here while a test sets `$GLOBALS['adct_review_stubs'] = 'Approval'`.
 */

namespace {
    /** wp_safe_redirect() throws this, so a test can read where the handler sent the dean. */
    if (! class_exists('FrontQueueRedirected', false)) {
        final class FrontQueueRedirected extends \RuntimeException
        {
        }
    }
}

namespace ADCT\ParishIntake\Review\Approval {

    if (! function_exists(__NAMESPACE__ . '\\__')) {
        function __(string $text, string $domain = 'default'): string
        {
            return $text;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\esc_html__')) {
        function esc_html__(string $text, string $domain = 'default'): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\esc_html')) {
        function esc_html(mixed $value): string
        {
            return htmlspecialchars(is_string($value) ? $value : '', ENT_QUOTES, 'UTF-8');
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\esc_attr')) {
        function esc_attr(mixed $value): string
        {
            return htmlspecialchars(is_string($value) ? $value : '', ENT_QUOTES, 'UTF-8');
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\esc_url')) {
        function esc_url(mixed $value): string
        {
            return htmlspecialchars(is_string($value) ? $value : '', ENT_QUOTES, 'UTF-8');
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\sanitize_key')) {
        function sanitize_key(string $key): string
        {
            return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)) ?? '';
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\sanitize_text_field')) {
        function sanitize_text_field(string $value): string
        {
            return trim(strip_tags($value));
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\sanitize_textarea_field')) {
        function sanitize_textarea_field(string $value): string
        {
            return trim(strip_tags($value));
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\wp_unslash')) {
        function wp_unslash(string $value): string
        {
            return stripslashes($value);
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\absint')) {
        function absint(mixed $value): int
        {
            return abs((int) $value);
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\admin_url')) {
        function admin_url(string $path = ''): string
        {
            return 'https://example.test/wp-admin/' . $path;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\add_query_arg')) {
        /**
         * @param array<string, scalar> $query
         */
        function add_query_arg(array $query, string $url): string
        {
            $parts = parse_url($url);
            $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'example.test')
                . ($parts['path'] ?? '/');
            parse_str($parts['query'] ?? '', $existing);
            $args = http_build_query([...$existing, ...$query]);

            return $args === '' ? $base : $base . '?' . $args;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\remove_query_arg')) {
        /**
         * @param list<string> $keys
         */
        function remove_query_arg(array $keys, string $url): string
        {
            $parts = parse_url($url);
            $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'example.test')
                . ($parts['path'] ?? '/');
            parse_str($parts['query'] ?? '', $query);
            foreach ($keys as $key) {
                unset($query[$key]);
            }
            $args = http_build_query($query);

            return $args === '' ? $base : $base . '?' . $args;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\home_url')) {
        function home_url(string $path = ''): string
        {
            return 'https://example.test' . $path;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\wp_get_referer')) {
        function wp_get_referer(): string|false
        {
            $referer = $_SERVER['HTTP_REFERER'] ?? false;

            return is_string($referer) && $referer !== '' ? $referer : false;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\wp_nonce_field')) {
        /**
         * The shared Approval-namespace copy in tests/Support/WordPressStubs.php
         * is authoritative and is loaded first by ReviewerNotificationPreferenceTest.
         * This declaration is retained only so this file still works when run on
         * its own; it records the same global, so a test cannot pass here and
         * fail there.
         */
        function wp_nonce_field(string $action = '-1', string $name = '_wpnonce', bool $referer = true): string
        {
            $GLOBALS['adct_test_nonce_fields'][] = ['action' => $action, 'name' => $name];
            $markup = '<input type="hidden" name="' . $name . '" value="nonce-for-' . $action . '" />';
            echo $markup;

            return $markup;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\is_user_logged_in')) {
        function is_user_logged_in(): bool
        {
            return ($GLOBALS['adct_front_user'] ?? null) instanceof \WP_User;
        }
    }

        /**
         * Nonce verification is a WordPress cryptographic service, not plugin logic.
         * The double answers only for the token this test file hands out, so a handler
         * that verifies the wrong action still fails its own test.
         */
        if (! function_exists(__NAMESPACE__ . '\\wp_verify_nonce')) {
            function wp_verify_nonce(string $nonce, string $action): bool
            {
                return $nonce === 'nonce-for-' . $action;
            }
        }

        /**
         * `wp_safe_redirect()` ends the request by exiting, which no assertion could
         * observe. Throwing here instead leaves `handleSave()`'s decision on the
         * stack, so the test can read where the handler would have sent the dean.
         */
        if (! function_exists(__NAMESPACE__ . '\\wp_safe_redirect')) {
            function wp_safe_redirect(string $location, int $status = 302): bool
            {
                throw new \FrontQueueRedirected($location);
            }
        }

    if (! function_exists(__NAMESPACE__ . '\\current_user_can')) {
        /**
         * The shared Approval-namespace copy in tests/Support/WordPressStubs.php
         * is authoritative — it resolves capabilities per *user id* rather than
         * from one flat list, which is what lets a test hold a reviewer's
         * entitlement while denying the same capability to someone else. This
         * declaration is retained only so the file still works when run on its
         * own, and setUp() seeds both schemes so either answer is the same.
         *
         * @return bool
         */
        function current_user_can(string $capability)
        {
            return in_array($capability, $GLOBALS['adct_front_caps'] ?? [], true);
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\wp_get_current_user')) {
        function wp_get_current_user(): ?\WP_User
        {
            $user = $GLOBALS['adct_front_user'] ?? null;

            return $user instanceof \WP_User ? $user : null;
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\add_shortcode')) {
        function add_shortcode(string $tag, callable $callback): void
        {
            $GLOBALS['adct_front_shortcodes'][$tag] = $callback;
        }
    }

    }
