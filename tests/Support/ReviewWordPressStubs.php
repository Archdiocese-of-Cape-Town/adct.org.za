<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

/**
 * WordPress stubs for src/Review, which the reviewer screen and the dean's front-end queue share.
 *
 * The screen tests already declare their WordPress doubles in the namespaces the code used to live in
 * (`Tests\Doubles\Admin` for the wp-admin screen, `Review\Approval` for the front-end queue), each with
 * its own globals. Rather than declare a third set that would race them, every function here forwards at
 * call time: to the Admin double, or to the Approval double while a test has set
 * `$GLOBALS['adct_review_stubs'] = 'Approval'`; then to a global function if one is loaded; then to the
 * other namespace's double; then to a plain fallback for the pure helpers. A stateful function with no double anywhere is a test bug,
 * so it fails loudly rather than pretending.
 */
if (! function_exists(__NAMESPACE__ . '\\review_stub')) {
    /** @param list<mixed> $arguments */
    function review_stub(string $name, array $arguments): mixed
    {
        $namespaces = ($GLOBALS['adct_review_stubs'] ?? 'Admin') === 'Approval'
            ? ['ADCT\\ParishIntake\\Review\\Approval\\', '\\', 'ADCT\\ParishIntake\\Tests\\Doubles\\Admin\\']
            : ['ADCT\\ParishIntake\\Tests\\Doubles\\Admin\\', '\\', 'ADCT\\ParishIntake\\Review\\Approval\\'];
        foreach ($namespaces as $namespace) {
            if (function_exists($namespace . $name)) {
                return ($namespace . $name)(...$arguments);
            }
        }
        $fallback = review_fallback($name);
        if ($fallback === null) {
            throw new \LogicException('No WordPress double for ' . $name . '() is loaded.');
        }

        return $fallback(...$arguments);
    }

    function review_fallback(string $name): ?\Closure
    {
    $escape = static fn (mixed $text = ''): string => htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
    $identity = static fn (mixed $text = ''): string => is_scalar($text) ? (string) $text : '';
    $pure = [
        '__' => $identity,
        'esc_html__' => $escape,
        'esc_html' => $escape,
        'esc_attr' => $escape,
        'esc_textarea' => $escape,
        'esc_url' => $identity,
        'absint' => static fn (mixed $value = 0): int => abs((int) $value),
        'sanitize_text_field' => static fn (mixed $value = ''): string => trim(strip_tags(is_scalar($value) ? (string) $value : '')),
        'sanitize_textarea_field' => static fn (mixed $value = ''): string => trim(strip_tags(is_scalar($value) ? (string) $value : '')),
        'sanitize_key' => static fn (mixed $value = ''): string => (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower(is_scalar($value) ? (string) $value : '')),
        'sanitize_email' => static fn (mixed $value = ''): string => is_scalar($value) && filter_var((string) $value, FILTER_VALIDATE_EMAIL) !== false ? (string) $value : '',
        'wp_unslash' => static fn (mixed $value = '') => is_string($value) ? stripslashes($value) : $value,
        'selected' => static function (mixed $a, mixed $b = true, bool $echo = true): string {
            $out = (string) $a === (string) $b ? " selected='selected'" : '';
            if ($echo) {
                echo $out;
            }

            return $out;
        },
        'checked' => static function (mixed $a, mixed $b = true, bool $echo = true): string {
            $out = (string) $a === (string) $b ? " checked='checked'" : '';
            if ($echo) {
                echo $out;
            }

            return $out;
        },
        'admin_url' => static fn (string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'),
        'add_query_arg' => static function (mixed ...$args): string {
            [$query, $url] = is_array($args[0]) ? [$args[0], (string) ($args[1] ?? '')] : [[(string) $args[0] => $args[1]], (string) ($args[2] ?? '')];
            $parts = explode('?', $url, 2);
            parse_str($parts[1] ?? '', $existing);

            return $parts[0] . '?' . http_build_query(array_merge($existing, $query));
        },
        'is_admin' => static fn (): bool => true,
        'get_option' => static fn (string $name, mixed $default = false): mixed => $default,
        'error_log' => static fn (string $message): bool => true,
    ];

    return $pure[$name] ?? null;
    }
}

// Declared one by one, because PHP has no way to declare a function from a name at run time.
if (! function_exists(__NAMESPACE__ . '\\__')) {
    function __(mixed ...$a): mixed { return review_stub('__', $a); }
    function esc_html__(mixed ...$a): mixed { return review_stub('esc_html__', $a); }
    function esc_html(mixed ...$a): mixed { return review_stub('esc_html', $a); }
    function esc_attr(mixed ...$a): mixed { return review_stub('esc_attr', $a); }
    function esc_textarea(mixed ...$a): mixed { return review_stub('esc_textarea', $a); }
    function esc_url(mixed ...$a): mixed { return review_stub('esc_url', $a); }
    function absint(mixed ...$a): mixed { return review_stub('absint', $a); }
    function sanitize_text_field(mixed ...$a): mixed { return review_stub('sanitize_text_field', $a); }
    function sanitize_textarea_field(mixed ...$a): mixed { return review_stub('sanitize_textarea_field', $a); }
    function sanitize_key(mixed ...$a): mixed { return review_stub('sanitize_key', $a); }
    function sanitize_email(mixed ...$a): mixed { return review_stub('sanitize_email', $a); }
    function wp_unslash(mixed ...$a): mixed { return review_stub('wp_unslash', $a); }
    function selected(mixed ...$a): mixed { return review_stub('selected', $a); }
    function checked(mixed ...$a): mixed { return review_stub('checked', $a); }
    function admin_url(mixed ...$a): mixed { return review_stub('admin_url', $a); }
    function add_query_arg(mixed ...$a): mixed { return review_stub('add_query_arg', $a); }
    function is_admin(mixed ...$a): mixed { return review_stub('is_admin', $a); }
    function get_option(mixed ...$a): mixed { return review_stub('get_option', $a); }
    function error_log(mixed ...$a): mixed { return review_stub('error_log', $a); }
    function remove_query_arg(mixed ...$a): mixed { return review_stub('remove_query_arg', $a); }
    function home_url(mixed ...$a): mixed { return review_stub('home_url', $a); }
    function wp_get_referer(mixed ...$a): mixed { return review_stub('wp_get_referer', $a); }
    function wp_nonce_field(mixed ...$a): mixed { return review_stub('wp_nonce_field', $a); }
    function wp_verify_nonce(mixed ...$a): mixed { return review_stub('wp_verify_nonce', $a); }
    function check_admin_referer(mixed ...$a): mixed { return review_stub('check_admin_referer', $a); }
    function current_user_can(mixed ...$a): mixed { return review_stub('current_user_can', $a); }
    function wp_get_current_user(mixed ...$a): mixed { return review_stub('wp_get_current_user', $a); }
    function get_current_user_id(mixed ...$a): mixed { return review_stub('get_current_user_id', $a); }
    function is_user_logged_in(mixed ...$a): mixed { return review_stub('is_user_logged_in', $a); }
    function wp_die(mixed ...$a): mixed { return review_stub('wp_die', $a); }
    function wp_safe_redirect(mixed ...$a): mixed { return review_stub('wp_safe_redirect', $a); }
    function add_shortcode(mixed ...$a): mixed { return review_stub('add_shortcode', $a); }
    function get_post_meta(mixed ...$a): mixed { return review_stub('get_post_meta', $a); }
    function get_current_screen(mixed ...$a): mixed { return review_stub('get_current_screen', $a); }
    function plugins_url(mixed ...$a): mixed { return review_stub('plugins_url', $a); }
    function wp_enqueue_style(mixed ...$a): mixed { return review_stub('wp_enqueue_style', $a); }
    function wp_enqueue_script(mixed ...$a): mixed { return review_stub('wp_enqueue_script', $a); }
    function add_submenu_page(mixed ...$a): mixed { return review_stub('add_submenu_page', $a); }
    function add_menu_page(mixed ...$a): mixed { return review_stub('add_menu_page', $a); }
    function nocache_headers(mixed ...$a): mixed { return review_stub('nocache_headers', $a); }
    function register_block_type(mixed ...$a): mixed { return review_stub('register_block_type', $a); }
}
