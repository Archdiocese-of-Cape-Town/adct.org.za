<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Attachments;

/**
 * The on-demand OCR control (ADR 0018), shared by the review screen, the Manual parser and the emailed token
 * page. Inert markup: assets/ocr.js binds to the data attributes, and nothing is fetched until a click.
 */
final class OcrControl
{
    /**
     * Plain-word layouts and the Tesseract PSM each stands for. The first is the default; assets/ocr-settings.js
     * holds the same list (OcrControlTest keeps them in step).
     */
    private const LAYOUTS = [
        'auto' => ['3', 'Automatic — works for most posters'],
        'sparse' => ['11', 'Words spread across the page'],
        'column' => ['4', 'One tall column'],
        'block' => ['6', 'One block of text'],
        'line' => ['7', 'A single line'],
        'word' => ['8', 'A single word'],
        'char' => ['10', 'A single character'],
    ];
    /**
     * The pinned jsDelivr paths assets/ocr.js loads tesseract.js and its core from, and its language data.
     * Path-scoped, as jsDelivr serves any package and a whole-origin source would be a CSP bypass.
     */
    public const TESSERACT_SCRIPTS = ['https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/', 'https://cdn.jsdelivr.net/npm/tesseract.js-core@5.1.1/'];
    public const TESSERACT_DATA = 'https://cdn.jsdelivr.net/npm/@tesseract.js-data/eng@1.0.0/';

    public function __construct(
        private readonly string $scriptUrl,
        private readonly string $styleUrl,
        private readonly string $settingsScriptUrl
    ) {
    }

    /** Plain tags for the standalone token page (no wp_head()); deferred, settings module first. */
    public function headTags(): string
    {
        return sprintf(
            '<link rel="stylesheet" href="%s">' . "\n" . '<script src="%s" defer></script>' . "\n" . '<script src="%s" defer></script>',
            esc_url($this->styleUrl),
            esc_url($this->settingsScriptUrl),
            esc_url($this->scriptUrl)
        );
    }

    /** The admin screens' equivalent of headTags(): ocr.js reads the settings module at start-up, so it depends on it. */
    public function enqueue(string $version): void
    {
        wp_enqueue_style('adct-parish-intake-ocr', $this->styleUrl, [], $version);
        wp_enqueue_script('adct-parish-intake-ocr-settings', $this->settingsScriptUrl, [], $version, true);
        wp_enqueue_script('adct-parish-intake-ocr', $this->scriptUrl, ['adct-parish-intake-ocr-settings'], $version, true);
    }

    /**
     * The CSP sources a page showing this control needs on top of default-src 'none': the poster (and the
     * fetch tesseract makes of it) from this site, exactly the plugin's own asset files (not 'self', which
     * would admit same-origin JSONP), and tesseract's pinned paths; it runs in a blob: worker and compiles WebAssembly.
     *
     * @param string $pageUrl The URL the page is served from, to resolve a relative asset URL.
     * @return array<string, string>
     */
    public function contentSecurityPolicy(string $pageUrl): array
    {
        $file = static function (string $url) use ($pageUrl): string {
            $origin = self::origin($url);

            return ($origin === '' ? self::origin($pageUrl) : $origin)
                . str_replace([';', ',', ' '], ['%3B', '%2C', '%20'], (string) (parse_url($url, PHP_URL_PATH) ?? '/'));
        };

        return [
            'img-src' => "'self'",
            'style-src' => $file($this->styleUrl),
            'script-src' => implode(' ', [$file($this->settingsScriptUrl), $file($this->scriptUrl), ...self::TESSERACT_SCRIPTS, "'wasm-unsafe-eval'"]),
            'worker-src' => 'blob:',
            'connect-src' => implode(' ', ["'self'", ...self::TESSERACT_SCRIPTS, self::TESSERACT_DATA]),
        ];
    }

    /**
     * The poster, its "Read text from this poster" button and the folded-away reading settings. Every id is
     * derived from the target field, so several posters on one page get independent panels.
     *
     * @param string $imageUrl A URL that serves the bytes to this browser only.
     * @param string $targetId The field (id, or name) the extracted text is appended to.
     */
    public function render(string $imageUrl, string $targetId, string $label = ''): string
    {
        return sprintf(
            '<div class="adct-ocr">'
            . '<img class="adct-ocr__preview" src="%1$s" alt="Event poster" loading="lazy">'
            . '<button type="button" class="button adct-ocr__trigger" data-adct-ocr data-image-url="%1$s" data-target="%2$s" aria-label="%3$s">%4$s</button>'
            . '<span class="adct-ocr__status" role="status" aria-live="polite"></span>'
            . '%5$s'
            . '</div>',
            esc_url($imageUrl),
            esc_attr($targetId),
            esc_attr($label === '' ? 'Read the text on this poster' : $label),
            esc_html__('Read text from this poster', 'adct-parish-intake'),
            $this->settingsPanel($targetId)
        );
    }

    /** A native <details>, so it folds with no script; nothing in it is stored or sent (ADR 0018). */
    private function settingsPanel(string $targetId): string
    {
        $base = 'adct-ocr-settings-' . (trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $targetId) ?? '', '-') ?: 'field');
        $options = '';
        foreach (self::LAYOUTS as $value => [$psm, $label]) {
            $options .= sprintf(
                '<option value="%s" data-psm="%s" title="%s">%s</option>',
                esc_attr($value),
                esc_attr($psm),
                esc_attr($label . ' — Tesseract PSM ' . $psm),
                esc_html($label)
            );
        }

        return sprintf(
            '<details class="adct-ocr__advanced" data-adct-ocr-settings>'
            . '<summary class="adct-ocr__advanced-summary" data-adct-ocr-summary title="%1$s">%2$s</summary>'
            . '<fieldset class="adct-ocr__settings">'
            . '<legend class="adct-ocr__settings-legend">%3$s</legend>'
            . '<p class="adct-ocr__settings-help">%4$s</p>'
            . '<span class="adct-ocr__field">'
            . '<label class="adct-ocr__settings-label" for="%5$s">%6$s</label>'
            . '<select class="adct-ocr__settings-select" id="%5$s" data-adct-ocr-layout>%7$s</select>'
            . '</span>'
            . '<span class="adct-ocr__field">'
            . '<label class="adct-ocr__settings-label" for="%8$s">%9$s</label>'
            . '<input class="adct-ocr__settings-slider" type="range" id="%8$s" data-adct-ocr-confidence min="0" max="100" step="5" value="0">'
            . '<output class="adct-ocr__settings-value" for="%8$s" data-adct-ocr-confidence-readout>Keep every line</output>'
            . '</span>'
            . '<p class="adct-ocr__settings-readout" data-adct-ocr-readout role="status" aria-live="polite"></p>'
            . '</fieldset>'
            . '</details>',
            esc_attr(self::LAYOUTS['auto'][1] . ' — Tesseract PSM ' . self::LAYOUTS['auto'][0]),
            esc_html__('Advanced', 'adct-parish-intake'),
            esc_html__('Reading settings', 'adct-parish-intake'),
            esc_html__('Optional. Leave these alone unless the text comes out jumbled, then try another layout and read the poster again.', 'adct-parish-intake'),
            esc_attr($base . '-layout'),
            esc_html__('How is the poster laid out?', 'adct-parish-intake'),
            $options,
            esc_attr($base . '-confidence'),
            esc_html__('Hide text the reader is unsure of', 'adct-parish-intake')
        );
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return '';
        }

        return strtolower(($parts['scheme'] ?? 'https') . '://' . $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
