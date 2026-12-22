<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

/**
 * WordPress stubs for src/Directory (the parish, deanery and sender screens and the directory store).
 *
 * Screen functions forward at call time, like ReviewWordPressStubs: to the `Tests\Doubles\Admin` double the screen
 * tests already drive (capabilities, nonces, wp_die), then to a global function, then to a plain fallback for
 * the pure helpers. A screen function with no double anywhere is a test bug, so it fails loudly.
 *
 * The cache functions are stateful and kept here, in globals a test resets: options in
 * `$GLOBALS['adct_directory_options']`, transients in `$GLOBALS['adct_directory_transients']` (writes refused
 * while `$GLOBALS['adct_directory_transient_writes_fail']` is true), and error_log() lines in
 * `$GLOBALS['adct_directory_log']`.
 */
if (! function_exists(__NAMESPACE__ . '\\directory_stub')) {
    /** @param list<mixed> $arguments */
    function directory_stub(string $name, array $arguments): mixed
    {
        foreach (['ADCT\\ParishIntake\\Tests\\Doubles\\Admin\\', '\\'] as $namespace) {
            if (function_exists($namespace . $name)) {
                return ($namespace . $name)(...$arguments);
            }
        }
        $escape = static fn (mixed $text = ''): string => htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
        $identity = static fn (mixed $text = ''): string => is_scalar($text) ? (string) $text : '';
        $attribute = static function (string $attribute, mixed $a, mixed $b = true, bool $echo = true): string {
            $out = (string) $a === (string) $b ? " {$attribute}='{$attribute}'" : '';
            if ($echo) {
                echo $out;
            }

            return $out;
        };
        $fallback = [
            'esc_html' => $escape,
            'esc_attr' => $escape,
            'esc_textarea' => $escape,
            'esc_html__' => $escape,
            'esc_url' => $identity,
            'esc_url_raw' => $identity,
            'sanitize_textarea_field' => static fn (mixed $value = ''): string => trim(strip_tags($identity($value))),
            'sanitize_title' => static fn (mixed $value = ''): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($identity($value))), '-'),
            'selected' => static fn (mixed ...$a): string => $attribute('selected', ...$a),
            'checked' => static fn (mixed ...$a): string => $attribute('checked', ...$a),
            'disabled' => static fn (mixed ...$a): string => $attribute('disabled', ...$a),
            'wp_nonce_field' => static function (string $action = '-1', string $name = '_wpnonce'): string {
                echo '<input type="hidden" name="' . $name . '" value="nonce:' . $action . '" />';

                return '';
            },
            'wp_nonce_url' => static fn (string $url, string $action = '-1'): string => $url . (str_contains($url, '?') ? '&' : '?') . '_wpnonce=nonce:' . $action,
            'submit_button' => static function (string $text = 'Save'): void {
                echo '<button type="submit">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</button>';
            },
            'get_current_user_id' => static fn (): int => (int) ($GLOBALS['adct_test_current_user_id'] ?? 0),
        ][$name] ?? null;
        if ($fallback === null) {
            throw new \LogicException('No WordPress double for ' . $name . '() is loaded.');
        }

        return $fallback(...$arguments);
    }
}

// Declared one by one, because PHP has no way to declare a function from a name at run time.
if (! function_exists(__NAMESPACE__ . '\\esc_html')) {
    function esc_html(mixed ...$a): mixed { return directory_stub('esc_html', $a); }
    function esc_html__(mixed ...$a): mixed { return directory_stub('esc_html__', $a); }
    function esc_attr(mixed ...$a): mixed { return directory_stub('esc_attr', $a); }
    function esc_textarea(mixed ...$a): mixed { return directory_stub('esc_textarea', $a); }
    function esc_url(mixed ...$a): mixed { return directory_stub('esc_url', $a); }
    function esc_url_raw(mixed ...$a): mixed { return directory_stub('esc_url_raw', $a); }
    function absint(mixed ...$a): mixed { return directory_stub('absint', $a); }
    function sanitize_text_field(mixed ...$a): mixed { return directory_stub('sanitize_text_field', $a); }
    function sanitize_textarea_field(mixed ...$a): mixed { return directory_stub('sanitize_textarea_field', $a); }
    function sanitize_key(mixed ...$a): mixed { return directory_stub('sanitize_key', $a); }
    function sanitize_title(mixed ...$a): mixed { return directory_stub('sanitize_title', $a); }
    function selected(mixed ...$a): mixed { return directory_stub('selected', $a); }
    function checked(mixed ...$a): mixed { return directory_stub('checked', $a); }
    function disabled(mixed ...$a): mixed { return directory_stub('disabled', $a); }
    function admin_url(mixed ...$a): mixed { return directory_stub('admin_url', $a); }
    function add_query_arg(mixed ...$a): mixed { return directory_stub('add_query_arg', $a); }
    function wp_nonce_field(mixed ...$a): mixed { return directory_stub('wp_nonce_field', $a); }
    function wp_nonce_url(mixed ...$a): mixed { return directory_stub('wp_nonce_url', $a); }
    function submit_button(mixed ...$a): mixed { return directory_stub('submit_button', $a); }
    function check_admin_referer(mixed ...$a): mixed { return directory_stub('check_admin_referer', $a); }
    function wp_die(mixed ...$a): mixed { return directory_stub('wp_die', $a); }
    function get_current_user_id(mixed ...$a): mixed { return directory_stub('get_current_user_id', $a); }
}

if (! function_exists(__NAMESPACE__ . '\\get_option')) {
    function get_option(string $name, mixed $default = false): mixed
    {
        return $GLOBALS['adct_directory_options'][$name] ?? $default;
    }

    function wp_cache_delete(string $key, string $group = ''): bool
    {
        $GLOBALS['adct_directory_cache_deletes'][] = $group . ':' . $key;

        return true;
    }

    function get_transient(string $key): mixed
    {
        return $GLOBALS['adct_directory_transients'][$key] ?? false;
    }

    function set_transient(string $key, mixed $value, int $expiration = 0): bool
    {
        if (($GLOBALS['adct_directory_transient_writes_fail'] ?? false) === true) {
            return false;
        }
        $GLOBALS['adct_directory_transients'][$key] = $value;

        return true;
    }

    function delete_transient(string $key): bool
    {
        unset($GLOBALS['adct_directory_transients'][$key]);

        return true;
    }

    function error_log(string $message): bool
    {
        $GLOBALS['adct_directory_log'][] = $message;

        return true;
    }
}
