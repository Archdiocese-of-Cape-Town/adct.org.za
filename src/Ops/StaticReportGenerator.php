<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Infra\Database\Schema;

/** Writes the manual parser's recent prototype rows to uploads/adct-parish-intake/latest-report.html. */
final class StaticReportGenerator
{
    private const HEADINGS = ['ID', 'Created', 'Sender', 'Classification', 'Title', 'Parish', 'Extracted fields'];

    public function __construct(private Schema $schema)
    {
    }

    /** @return array{path: string, url: string}|null */
    public function generate(int $limit = 50): ?array
    {
        if (! function_exists('wp_upload_dir')) {
            return null;
        }

        $uploads = wp_upload_dir();

        if (! empty($uploads['error'])) {
            return null;
        }

        $dir = trailingslashit($uploads['basedir']) . 'adct-parish-intake';
        $path = trailingslashit($dir) . 'latest-report.html';

        if ((! is_dir($dir) && ! wp_mkdir_p($dir)) || file_put_contents($path, $this->renderHtml($this->schema->fetchRecent($limit))) === false) {
            return null;
        }

        return ['path' => $path, 'url' => trailingslashit($uploads['baseurl']) . 'adct-parish-intake/latest-report.html'];
    }

    /** @param list<array<string, mixed>> $rows */
    private function renderHtml(array $rows): string
    {
        $text = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $items = '';

        foreach ($rows as $row) {
            $items .= '<tr><td>' . (int) $row['id'] . '</td>';

            foreach (['created_at', 'sender_email', 'classification', 'title', 'parish_name'] as $column) {
                $items .= '<td>' . $text($row[$column]) . '</td>';
            }

            $items .= '<td><pre>' . $text($row['extracted_payload']) . '</pre></td></tr>';
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>ADCT Parish Intake Snapshot</title><style>body{font-family:Arial,sans-serif;margin:2rem;}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:.5rem;vertical-align:top}pre{white-space:pre-wrap;margin:0}</style></head><body><h1>ADCT Parish Intake Snapshot</h1><p>Generated at '
            . $text(gmdate('c')) . '</p><table><thead><tr><th>' . implode('</th><th>', self::HEADINGS)
            . '</th></tr></thead><tbody>' . $items . '</tbody></table></body></html>';
    }
}
