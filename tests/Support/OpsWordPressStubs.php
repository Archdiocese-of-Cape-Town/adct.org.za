<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

/**
 * WordPress stubs for src/Ops (health, jobs, outbound mail, audit log, help, retention and the parser screens).
 *
 * Each function forwards at call time, like DirectoryWordPressStubs: to the `Tests\Doubles\Admin` double the screen
 * tests already drive (capabilities, nonces, wp_die, the current screen), then to a global function, then to a
 * plain fallback. A function with no double anywhere is a test bug, so it fails loudly. error_log() lines are
 * also kept in `$GLOBALS['adct_ops_log']`. The option functions are in WordPressOptionsStubs.php.
 */
if (! function_exists(__NAMESPACE__ . '\\ops_stub')) {
    /** @param list<mixed> $arguments */
    function ops_stub(string $name, array $arguments): mixed
    {
        foreach (['ADCT\\ParishIntake\\Tests\\Doubles\\Admin\\', '\\'] as $namespace) {
            if (function_exists($namespace . $name) && ($namespace !== '\\' || $name !== 'error_log')) {
                return ($namespace . $name)(...$arguments);
            }
        }
        $escape = static fn (mixed $text = ''): string => htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
        $fallback = [
            '__' => static fn (string $text): string => $text,
            'esc_html' => $escape,
            'esc_attr' => $escape,
            'esc_textarea' => $escape,
            'esc_html__' => $escape,
            'esc_url' => static fn (mixed $url = ''): string => (string) $url,
            'admin_url' => static fn (string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'),
            'is_email' => static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'error_log' => static fn (string $message): bool => true,
            'esc_url_raw' => static fn (mixed $url = ''): string => is_string($url) ? trim($url) : '',
            'sanitize_email' => static fn (mixed $email = ''): string => is_string($email) ? trim($email) : '',
            'sanitize_textarea_field' => static fn (mixed $text = ''): string => is_string($text) ? trim($text) : '',
            'wp_json_encode' => static fn (mixed $data, int $flags = 0): string|false => json_encode($data, $flags),
            'checked' => static fn (mixed $checked, mixed $current = true, bool $echo = true): string => ops_checked($checked, $current, $echo),
            'selected' => static fn (mixed $selected, mixed $current = true, bool $echo = true): string => ops_checked($selected, $current, $echo, 'selected'),
            'wp_nonce_url' => static fn (string $url, string $action = '-1'): string => $url . '&_wpnonce=' . rawurlencode($action),
            'submit_button' => static function (string $text = 'Save Changes'): void {
                echo '<button type="submit" class="button button-primary">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</button>';
            },
        ][$name] ?? null;
        if ($fallback === null) {
            throw new \LogicException('No WordPress double for ' . $name . '() is loaded.');
        }

        return $fallback(...$arguments);
    }
}

if (! function_exists(__NAMESPACE__ . '\\ops_checked')) {
    /** checked() and selected(): WordPress prints the attribute only when it applies, never as `checked="0"`. */
    function ops_checked(mixed $checked, mixed $current, bool $echo, string $type = 'checked'): string
    {
        $value = static fn (mixed $v): string => is_bool($v) ? ($v ? '1' : '') : (is_scalar($v) ? (string) $v : '');
        $result = $value($checked) === $value($current) ? " {$type}='{$type}'" : '';
        if ($echo) {
            echo $result;
        }

        return $result;
    }
}

// Declared one by one, because PHP has no way to declare a function from a name at run time.
if (! function_exists(__NAMESPACE__ . '\\esc_html')) {
    function __(mixed ...$a): mixed { return ops_stub('__', $a); }
    function absint(mixed ...$a): mixed { return ops_stub('absint', $a); }
    function add_action(mixed ...$a): mixed { return ops_stub('add_action', $a); }
    function add_menu_page(mixed ...$a): mixed { return ops_stub('add_menu_page', $a); }
    function add_submenu_page(mixed ...$a): mixed { return ops_stub('add_submenu_page', $a); }
    function add_query_arg(mixed ...$a): mixed { return ops_stub('add_query_arg', $a); }
    function admin_url(mixed ...$a): mixed { return ops_stub('admin_url', $a); }
    function check_admin_referer(mixed ...$a): mixed { return ops_stub('check_admin_referer', $a); }
    function checked(mixed ...$a): mixed { return ops_stub('checked', $a); }
    function current_user_can(mixed ...$a): mixed { return ops_stub('current_user_can', $a); }
    function esc_attr(mixed ...$a): mixed { return ops_stub('esc_attr', $a); }
    function esc_html(mixed ...$a): mixed { return ops_stub('esc_html', $a); }
    function esc_html__(mixed ...$a): mixed { return ops_stub('esc_html__', $a); }
    function esc_textarea(mixed ...$a): mixed { return ops_stub('esc_textarea', $a); }
    function esc_url(mixed ...$a): mixed { return ops_stub('esc_url', $a); }
    function esc_url_raw(mixed ...$a): mixed { return ops_stub('esc_url_raw', $a); }
    function get_current_screen(mixed ...$a): mixed { return ops_stub('get_current_screen', $a); }
    function is_admin(mixed ...$a): mixed { return ops_stub('is_admin', $a); }
    function is_email(mixed ...$a): mixed { return ops_stub('is_email', $a); }
    function plugins_url(mixed ...$a): mixed { return ops_stub('plugins_url', $a); }
    function sanitize_email(mixed ...$a): mixed { return ops_stub('sanitize_email', $a); }
    function sanitize_key(mixed ...$a): mixed { return ops_stub('sanitize_key', $a); }
    function sanitize_text_field(mixed ...$a): mixed { return ops_stub('sanitize_text_field', $a); }
    function sanitize_textarea_field(mixed ...$a): mixed { return ops_stub('sanitize_textarea_field', $a); }
    function selected(mixed ...$a): mixed { return ops_stub('selected', $a); }
    function submit_button(mixed ...$a): mixed { return ops_stub('submit_button', $a); }
    function wp_die(mixed ...$a): mixed { return ops_stub('wp_die', $a); }
    function wp_json_encode(mixed ...$a): mixed { return ops_stub('wp_json_encode', $a); }
    function wp_nonce_field(mixed ...$a): mixed { return ops_stub('wp_nonce_field', $a); }
    function wp_nonce_url(mixed ...$a): mixed { return ops_stub('wp_nonce_url', $a); }
    function wp_safe_redirect(mixed ...$a): mixed { return ops_stub('wp_safe_redirect', $a); }
    function wp_unslash(mixed ...$a): mixed { return ops_stub('wp_unslash', $a); }

    function error_log(string $message): bool
    {
        $GLOBALS['adct_ops_log'][] = $message;

        return ops_stub('error_log', [$message]);
    }
}
