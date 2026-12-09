<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Events\ChangeDiff;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use DateTimeImmutable;
use DateTimeZone;
use WP_Post;

/**
 * The read-only change history on the event edit screen (ADR 0008 point 4). Revert and unpublish stay
 * in the permissioned, audited mail links; a button here would be a second, unaudited path.
 */
final class ChangeHistoryBox
{
    use EventTrail;

    public const BOX_ID = 'adct_event_change_history';
    public const LIMIT = 25;

    public function __construct(private readonly DatabaseConnectionInterface $database)
    {
    }

    public function register(): void
    {
        add_meta_box(self::BOX_ID, __('Change history', 'adct-parish-intake'), [$this, 'renderMetaBox'], 'adct_event', 'normal', 'high');
    }

    /**
     * The newest changes of one event first.
     *
     * @return list<array<string, mixed>>
     */
    public function changes(int $eventId): array
    {
        if ($eventId <= 0) {
            return [];
        }
        return $this->rows($this->database->prepare(
            'SELECT id, event_id, actor, kind, before_payload, after_payload, notified_at, reverted_by, reverted_at, created_at'
            . ' FROM ' . $this->table('adct_pi_event_changes') . ' WHERE event_id = %d ORDER BY id DESC LIMIT %d',
            $eventId,
            self::LIMIT
        ));
    }

    /** The trail names who made each change, so the check is per post and inside the renderer. */
    public function renderMetaBox(WP_Post $post): void
    {
        if (! current_user_can('edit_post', $post->ID)) {
            return;
        }

        echo '<div class="adct-change-history">';
        try {
            $rows = $this->changes((int) $post->ID);
        } catch (\RuntimeException $e) {
            // A failed read must not take the edit screen down with it.
            error_log('[ADCT Parish Intake] Change history unavailable: ' . $e->getMessage());
            echo '<p>' . esc_html__('The change history could not be read just now.', 'adct-parish-intake') . '</p></div>';
            return;
        }
        if ($rows === []) {
            echo '<p>' . esc_html__('No changes have been recorded for this event since it arrived in WordPress.', 'adct-parish-intake') . '</p></div>';
            return;
        }

        echo '<p>' . esc_html__(
            'The most recent change first. Reverting or taking an event off the events page is done from the change notice mail, which is permissioned and recorded.',
            'adct-parish-intake'
        ) . '</p><table class="widefat striped adct-change-history__table"><thead><tr>';
        foreach ([__('Change', 'adct-parish-intake'), __('When', 'adct-parish-intake'), __('Recorded by', 'adct-parish-intake'), __('What changed', 'adct-parish-intake')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $this->renderRow($row);
        }
        echo '</tbody></table></div>';
    }

    /** @param array<string, mixed> $row */
    private function renderRow(array $row): void
    {
        echo '<tr><td><span class="adct-change-history__id">' . esc_html__('Change', 'adct-parish-intake')
            . ' #' . esc_html(self::text($row['id'] ?? null, '?')) . '</span> '
            . esc_html(self::text($row['kind'] ?? null, 'change')) . '</td>';
        echo '<td>' . esc_html(self::localDate($row['created_at'] ?? null));
        $reverted = self::text($row['reverted_by'] ?? null, '');
        if ($reverted !== '') {
            echo '<br><span class="adct-change-history__reverted">' . esc_html__('Reverted by', 'adct-parish-intake') . ' ' . esc_html($reverted) . '</span>';
        }
        echo '</td><td>' . esc_html(self::text($row['actor'] ?? null, __('unknown', 'adct-parish-intake'))) . '</td><td>';

        // Both sides must decode: ChangeDiff reads a missing side as every field cleared.
        $before = ChangeDiff::decode($row['before_payload'] ?? null);
        $after = ChangeDiff::decode($row['after_payload'] ?? null);
        $lines = $before['ok'] && $after['ok'] ? ChangeDiff::rows($before['snapshot'], $after['snapshot']) : null;
        if ($lines === null) {
            echo '<em>' . esc_html__('Note: the before and after details of this change could not be read.', 'adct-parish-intake') . '</em>';
        } elseif ($lines === []) {
            echo '<em>' . esc_html__('No field-level difference was recorded.', 'adct-parish-intake') . '</em>';
        } else {
            echo '<ul class="adct-change-history__diff">';
            foreach ($lines as $line) {
                echo '<li>' . esc_html($line['label'] . ': ' . $line['before'] . ' -> ' . $line['after']) . '</li>';
            }
            echo '</ul>';
        }
        echo '</td></tr>';
    }

    private static function text(mixed $value, string $fallback): string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : $fallback;
    }

    /** Stored UTC, shown in local time day-first; an unparseable value is shown as stored. */
    private static function localDate(mixed $stored): string
    {
        if (! is_string($stored) || trim($stored) === '') {
            return __('unknown', 'adct-parish-intake');
        }
        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $stored, new DateTimeZone('UTC'));

        return $date === false ? $stored : $date->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('d/m/Y H:i');
    }
}
