<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Publish\Events;

use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Events\RRulePresetMapper;
use ADCT\ParishIntake\Core\Support\SystemClock;
use ADCT\ParishIntake\Publish\Events\EventEditor;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\WordPress\Database\Repository\ParishRepository;
use ADCT\ParishIntake\WordPress\Database\Repository\VenueRepository;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** The details box: saved values back in the form, and readable venue labels. */
final class EventEditorDetailsBoxTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../../Support/WordPressEventEditorStubs.php';
        $GLOBALS['adct_test_post_caps'] = true;
        $GLOBALS['adct_test_transients'] = [];
        $GLOBALS['adct_publishing_meta'][41] = [
            'parish_id' => '3',
            'venue_id' => '8',
            'start_local' => '2026-10-10T16:00',
            'rrule' => 'FREQ=MONTHLY;BYDAY=1FR',
            'exdates' => ['2026-11-06T16:00'],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['adct_test_post_caps'], $GLOBALS['adct_test_transients'], $GLOBALS['adct_publishing_meta'][41]);
    }

    /** The separator was stored double-encoded, so every venue read "Hall Ã¢â‚¬â€ St Mary". */
    public function testVenueOptionsNameTheirParishWithARealDash(): void
    {
        $markup = $this->render();

        self::assertStringContainsString('>Parish Hall — St Mary</option>', $markup);
        self::assertStringContainsString('>Old Church — St Mary (inactive)</option>', $markup);
        self::assertStringNotContainsString('Ã', $markup);
    }

    public function testSavedMetaIsShownInTheFormAndPresetsAreRecognised(): void
    {
        $markup = $this->render();

        self::assertStringContainsString('<option value="3" selected="selected">St Mary</option>', $markup);
        self::assertStringContainsString('data-parish-id="3" selected="selected">Parish Hall', $markup);
        self::assertStringContainsString('<option value="monthly_ordinal" selected="selected">', $markup);
        self::assertStringContainsString('<option value="FR" selected="selected">Friday</option>', $markup);
        self::assertStringContainsString('>Monthly on an ordinal weekday</option>', $markup);
        self::assertStringContainsString('<option value="5">Closed Chapel (inactive)</option>', $markup);
        self::assertStringContainsString('value="2026-10-10T16:00"', $markup);
        self::assertStringContainsString('>2026-11-06T16:00</textarea>', $markup);
        self::assertStringContainsString('<code id="adct-event-rrule-preview">FREQ=MONTHLY;BYDAY=1FR</code>', $markup);
        self::assertStringContainsString('name="' . EventEditor::NONCE_FIELD . '" value="' . EventEditor::NONCE_ACTION_PREFIX . '41"', $markup);
    }

    private function render(): string
    {
        $database = new EditorDirectoryDatabase();
        $timezone = new DateTimeZone('Africa/Johannesburg');
        $editor = new EventEditor(
            new ParishRepository($database),
            new VenueRepository($database),
            new EventValidator($timezone),
            new RRulePresetMapper(),
            $timezone,
            new SystemClock()
        );
        ob_start();
        try {
            $editor->renderMetaBox(new \WP_Post(41));
        } finally {
            $markup = (string) ob_get_clean();
        }
        return $markup;
    }
}

/** Answers the editor's two directory reads: parishes, then venues. */
final class EditorDirectoryDatabase implements DatabaseConnectionInterface
{
    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return $query;
    }

    public function query(string $query): int|false
    {
        return 0;
    }

    public function getRow(string $query): ?array
    {
        return null;
    }

    public function getResults(string $query): array
    {
        return str_contains($query, 'adct_pi_venues')
            ? [
                ['id' => 8, 'parish_id' => 3, 'name' => 'Parish Hall', 'status' => 'active'],
                ['id' => 9, 'parish_id' => 3, 'name' => 'Old Church', 'status' => 'inactive'],
            ]
            : [
                ['id' => 3, 'name' => 'St Mary', 'slug' => 'st-mary', 'status' => 'active'],
                ['id' => 5, 'name' => 'Closed Chapel', 'slug' => 'closed-chapel', 'status' => 'inactive'],
            ];
    }

    public function escapeLike(string $text): string
    {
        return $text;
    }

    public function insertId(): int
    {
        return 0;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return '';
    }
}
