<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Ops;

use ADCT\ParishIntake\Ops\HealthPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Support/OpsWordPressStubs.php';

/** ADR 0032: the Health page's AI and OCR usage section. */
final class HealthPageUsageTest extends TestCase
{
    public function testTotalsAndDaysAreShownWithEveryCounterAndEscaped(): void
    {
        $html = HealthPage::usageSection([
            self::row('2026-12-14', 'ai', 'openrouter', '<b>model</b>', [3, 1, 1, 0, 0, 2]),
            self::row('2026-12-13', 'ai', 'openrouter', '<b>model</b>', [4, 0, 0, 1, 1, 0]),
            self::row('2026-12-13', 'ocr', 'OCR.space', '', [2, 0, 0, 0, 0, 0]),
        ], 30, 'https://example.test/30', 'https://example.test/90');

        self::assertStringContainsString('<h2 id="ai-ocr-usage">AI and OCR usage</h2>', $html);
        self::assertStringContainsString('<strong>30 days</strong> | <a href="https://example.test/90">90 days</a>', $html);
        self::assertStringNotContainsString('<b>model</b>', $html);
        // Totals: 7 requests, 1 failed, 1 timed out, 1 rate limited, 1 cap hit, 2 cooldown skips.
        self::assertStringContainsString('<td>AI</td><td>openrouter</td><td>&lt;b&gt;model&lt;/b&gt;</td><td>7</td><td>1</td><td>1</td><td>1</td><td>1</td><td>2</td>', $html);
        self::assertStringContainsString('<td>2026-12-13</td><td>OCR</td><td>OCR.space</td><td>—</td><td>2</td>', $html);
        foreach (['Requests', 'Failed', 'Timed out', 'Provider rate limit', 'Daily limit reached', 'Skipped while cooling down'] as $heading) {
            self::assertStringContainsString('<th>' . $heading . '</th>', $html);
        }
    }

    public function testAnEmptyPeriodSaysSoAndOffersTheOtherRange(): void
    {
        $html = HealthPage::usageSection([], 90, 'https://example.test/30', 'https://example.test/90');

        self::assertStringContainsString('in the last 90 days', $html);
        self::assertStringContainsString('<a href="https://example.test/30">30 days</a> | <strong>90 days</strong>', $html);
        self::assertStringContainsString('No AI or OCR requests in this period.', $html);
    }

    /**
     * @param array{int, int, int, int, int, int} $counts
     * @return array<string, mixed>
     */
    private static function row(string $day, string $service, string $provider, string $model, array $counts): array
    {
        return ['usage_date' => $day, 'service' => $service, 'provider' => $provider, 'model' => $model]
            + array_combine(['calls', 'failures', 'timeouts', 'rate_limited', 'cap_hits', 'cooldown_skips'], $counts);
    }
}
