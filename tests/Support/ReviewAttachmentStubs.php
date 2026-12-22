<?php

declare(strict_types=1);

/**
 * Escapers for src/Review/Attachments (poster preview and OCR control), shared by every test that renders
 * them. htmlspecialchars-based, like WordPress's own filters closely enough to catch an attribute break-out;
 * `&` is encoded once, so expectations must not pre-escape their input.
 */

namespace ADCT\ParishIntake\Review\Attachments {
    if (! function_exists(__NAMESPACE__ . '\\esc_url')) {
        function esc_url(mixed $value): string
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

    if (! function_exists(__NAMESPACE__ . '\\esc_html')) {
        function esc_html(mixed $value): string
        {
            return htmlspecialchars(is_string($value) ? $value : '', ENT_QUOTES, 'UTF-8');
        }
    }

    if (! function_exists(__NAMESPACE__ . '\\esc_html__')) {
        function esc_html__(string $text, string $domain = 'default'): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
    }
}
