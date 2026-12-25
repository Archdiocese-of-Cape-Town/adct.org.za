<?php

declare(strict_types=1);

/**
 * WordPress doubles for the My events portal (ADR 0028). Only the portal's own namespace is declared here, so
 * no other suite can pick these up; the Review-namespace helpers the portal reuses forward to the Approval
 * doubles while a test sets `$GLOBALS['adct_review_stubs'] = 'Approval'`.
 *
 * Globals: `adct_portal_user` (the signed-in \WP_User or null), `adct_portal_posts` (id => \WP_Post),
 * `adct_portal_meta` (id => key => value), `adct_portal_terms` (id => list of slugs), `adct_portal_errors`.
 */

namespace {
    require_once __DIR__ . '/../../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../../Support/WordPressAuthDoubles.php';
    require_once __DIR__ . '/../../../Support/FrontQueueWordPressStubs.php';
    require_once __DIR__ . '/../../../Support/ReviewWordPressStubs.php';
    require_once __DIR__ . '/../../../Support/WordPressPublicEventStubs.php';
}

namespace ADCT\ParishIntake\Review\Portal {

    if (! function_exists(__NAMESPACE__ . '\\__')) {
        function __(string $text, string $domain = 'default'): string
        {
            return $text;
        }

        function esc_html__(string $text, string $domain = 'default'): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }

        function esc_html(mixed $text): string
        {
            return htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
        }

        function esc_attr(mixed $text): string
        {
            return htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
        }

        function esc_url(mixed $url): string
        {
            return htmlspecialchars(is_string($url) ? $url : '', ENT_QUOTES, 'UTF-8');
        }

        function sanitize_key(string $key): string
        {
            return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)) ?? '';
        }

        function sanitize_text_field(string $value): string
        {
            return trim(strip_tags($value));
        }

        function sanitize_textarea_field(string $value): string
        {
            return trim(strip_tags($value));
        }

        function wp_unslash(mixed $value): mixed
        {
            return is_string($value) ? stripslashes($value) : $value;
        }

        function absint(mixed $value): int
        {
            return abs((int) $value);
        }

        function admin_url(string $path = ''): string
        {
            return 'https://example.test/wp-admin/' . $path;
        }

        /** @param array<string, scalar> $query */
        function add_query_arg(array $query, string $url): string
        {
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $existing);
            $args = http_build_query([...$existing, ...$query]);

            return 'https://example.test' . ($parts['path'] ?? '/') . ($args === '' ? '' : '?' . $args);
        }

        /** @param list<string> $keys */
        function remove_query_arg(array $keys, string $url = 'https://example.test/my-events/'): string
        {
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $query);
            foreach ($keys as $key) {
                unset($query[$key]);
            }
            $args = http_build_query($query);

            return 'https://example.test' . ($parts['path'] ?? '/') . ($args === '' ? '' : '?' . $args);
        }

        function wp_get_referer(): string|false
        {
            return 'https://example.test/my-events/?adct_pi_portal=edit&event=5';
        }

        /** Honours $echo, unlike the shared Approval double, because the cancel form builds a string. */
        function wp_nonce_field(string $action = '-1', string $name = '_wpnonce', bool $referer = true, bool $echo = true): string
        {
            $markup = '<input type="hidden" name="' . $name . '" value="nonce-for-' . $action . '" />';
            if ($echo) {
                echo $markup;
            }

            return $markup;
        }

        function wp_verify_nonce(string $nonce, string $action): bool
        {
            return $nonce === 'nonce-for-' . $action;
        }

        function wp_safe_redirect(string $location, int $status = 302): bool
        {
            throw new \FrontQueueRedirected($location);
        }

        function is_user_logged_in(): bool
        {
            return ($GLOBALS['adct_portal_user'] ?? null) instanceof \WP_User;
        }

        function wp_get_current_user(): \WP_User
        {
            return $GLOBALS['adct_portal_user'] ?? new \WP_User(0, '');
        }

        function add_shortcode(string $tag, callable $callback): void
        {
            $GLOBALS['adct_portal_shortcodes'][$tag] = $callback;
        }

        function wp_max_upload_size(): int
        {
            return $GLOBALS['adct_portal_max_upload'] ?? 0;
        }

        /** Test files are not real uploads; only a path a test registered counts as one. */
        function is_uploaded_file(string $path): bool
        {
            return in_array($path, $GLOBALS['adct_portal_uploads'] ?? [], true);
        }

        function error_log(string $message): bool
        {
            $GLOBALS['adct_portal_errors'][] = $message;

            return true;
        }

        function get_post(int $id): ?\WP_Post
        {
            return $GLOBALS['adct_portal_posts'][$id] ?? null;
        }

        function get_post_meta(int $id, string $key, bool $single = false): mixed
        {
            return $GLOBALS['adct_portal_meta'][$id][$key] ?? '';
        }

        /** @return list<string> */
        function wp_get_object_terms(int $id, string $taxonomy, array $args = []): array
        {
            return $GLOBALS['adct_portal_terms'][$id] ?? [];
        }
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Review\Portal {

    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
    use DateTimeImmutable;

    if (! class_exists(PortalRecordingDatabase::class, false)) {
        /** Records every statement after binding its arguments; answers reads from queued rows. */
        final class PortalRecordingDatabase extends DatabaseConnection
        {
            /** @var list<string> */
            public array $queries = [];

            /** @var list<array<string, mixed>> */
            public array $results = [];

            /** @var array<string, array<string, mixed>|null> a substring of the SQL => the row it reads */
            public array $rows = [];

            public string $failOn = '';

            private string $error = '';

            public function __construct()
            {
            }

            public function prefix(): string
            {
                return 'wp_';
            }

            public function prepare(string $query, mixed ...$arguments): string
            {
                foreach ($arguments as $argument) {
                    $value = is_int($argument) || is_float($argument) ? (string) $argument
                        : ($argument === null ? 'NULL' : "'" . str_replace("'", "''", (string) $argument) . "'");
                    $query = preg_replace('/%[dfs]/', str_replace(['\\', '$'], ['\\\\', '\\$'], $value), $query, 1) ?? $query;
                }

                return $query;
            }

            public function query(string $query): int|false
            {
                $this->queries[] = $query;
                if ($this->failOn !== '' && str_contains($query, $this->failOn)) {
                    $this->error = 'refused';

                    return false;
                }

                return 1;
            }

            public function getRow(string $query): ?array
            {
                $this->queries[] = $query;
                foreach ($this->rows as $needle => $row) {
                    if (str_contains($query, $needle)) {
                        return $row;
                    }
                }

                return null;
            }

            public function getResults(string $query): array
            {
                $this->queries[] = $query;

                return $this->results;
            }

            public function insertId(): int
            {
                return 42;
            }

            public function clearLastError(): void
            {
                $this->error = '';
            }

            public function lastError(): string
            {
                return $this->error;
            }
        }

        final class PortalTestClock implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-10-01 08:00:00 UTC');
            }
        }
    }
}
