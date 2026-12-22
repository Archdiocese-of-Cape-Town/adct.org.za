<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Admin;

/**
 * WordPress stubs for src/Intake/Admin (the Sources, Mailboxes and Inbox screens).
 *
 * Each function forwards at call time, like DirectoryWordPressStubs: to the `Tests\Doubles\Admin` double the screen
 * tests already drive (capabilities, nonces, wp_die), then to a global function, then to a plain fallback. A
 * function with no double anywhere is a test bug, so it fails loudly. error_log() lines are kept in
 * `$GLOBALS['adct_intake_log']`.
 */
if (! function_exists(__NAMESPACE__ . '\\intake_stub')) {
    /** @param list<mixed> $arguments */
    function intake_stub(string $name, array $arguments): mixed
    {
        foreach (['ADCT\\ParishIntake\\Tests\\Doubles\\Admin\\', '\\'] as $namespace) {
            if (function_exists($namespace . $name)) {
                return ($namespace . $name)(...$arguments);
            }
        }
        $escape = static fn (mixed $text = ''): string => htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES, 'UTF-8');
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
            'esc_html__' => $escape,
            'esc_url' => static fn (mixed $url = ''): string => is_scalar($url) ? (string) $url : '',
            'absint' => static fn (mixed $value = 0): int => abs((int) $value),
            'sanitize_key' => static fn (mixed $key = ''): string => (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower(is_scalar($key) ? (string) $key : '')),
            'number_format_i18n' => static fn (mixed $number, int $decimals = 0): string => number_format((float) $number, $decimals),
            'selected' => static fn (mixed ...$a): string => $attribute('selected', ...$a),
            'checked' => static fn (mixed ...$a): string => $attribute('checked', ...$a),
            'disabled' => static fn (mixed ...$a): string => $attribute('disabled', ...$a),
            'add_submenu_page' => static fn (mixed ...$a): string => '',
            'wp_nonce_field' => static function (string $action = '-1', string $name = '_wpnonce'): string {
                echo '<input type="hidden" name="' . $name . '" value="nonce:' . $action . '" />';

                return '';
            },
            'submit_button' => static function (string $text = 'Save'): void {
                echo '<button type="submit">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</button>';
            },
        ][$name] ?? null;
        if ($fallback === null) {
            throw new \LogicException('No WordPress double for ' . $name . '() is loaded.');
        }

        return $fallback(...$arguments);
    }
}

// Declared one by one, because PHP has no way to declare a function from a name at run time.
if (! function_exists(__NAMESPACE__ . '\\esc_html')) {
    function absint(mixed ...$a): mixed { return intake_stub('absint', $a); }
    function add_query_arg(mixed ...$a): mixed { return intake_stub('add_query_arg', $a); }
    function add_submenu_page(mixed ...$a): mixed { return intake_stub('add_submenu_page', $a); }
    function admin_url(mixed ...$a): mixed { return intake_stub('admin_url', $a); }
    function check_admin_referer(mixed ...$a): mixed { return intake_stub('check_admin_referer', $a); }
    function checked(mixed ...$a): mixed { return intake_stub('checked', $a); }
    function current_user_can(mixed ...$a): mixed { return intake_stub('current_user_can', $a); }
    function disabled(mixed ...$a): mixed { return intake_stub('disabled', $a); }
    function esc_attr(mixed ...$a): mixed { return intake_stub('esc_attr', $a); }
    function esc_html(mixed ...$a): mixed { return intake_stub('esc_html', $a); }
    function esc_html__(mixed ...$a): mixed { return intake_stub('esc_html__', $a); }
    function esc_url(mixed ...$a): mixed { return intake_stub('esc_url', $a); }
    function number_format_i18n(mixed ...$a): mixed { return intake_stub('number_format_i18n', $a); }
    function sanitize_key(mixed ...$a): mixed { return intake_stub('sanitize_key', $a); }
    function sanitize_text_field(mixed ...$a): mixed { return intake_stub('sanitize_text_field', $a); }
    function selected(mixed ...$a): mixed { return intake_stub('selected', $a); }
    function submit_button(mixed ...$a): mixed { return intake_stub('submit_button', $a); }
    function wp_die(mixed ...$a): mixed { return intake_stub('wp_die', $a); }
    function wp_nonce_field(mixed ...$a): mixed { return intake_stub('wp_nonce_field', $a); }
    function wp_safe_redirect(mixed ...$a): mixed { return intake_stub('wp_safe_redirect', $a); }
    function wp_unslash(mixed ...$a): mixed { return intake_stub('wp_unslash', $a); }

    function error_log(string $message): bool
    {
        $GLOBALS['adct_intake_log'][] = $message;

        return true;
    }
}
