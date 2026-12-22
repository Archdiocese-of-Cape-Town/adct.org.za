<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Matching\MatchReviewPolicy;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Ops\RetentionStore;
use ADCT\ParishIntake\Plugin;
use ADCT\ParishIntake\Review\ReviewQueueRepository;

/**
 * #258: the queue's SQL must file the same synthetic rows under the same tabs on MySQL, MariaDB and WordPress
 * Playground's SQLite. Run by verify-plugin.php (wp-env) and by scripts/test-playground.mjs.
 */
final class QueueClassificationCheck
{
    /** Every tab that lists candidates; the queue throws on any other category. */
    private const TABS = ['unknown_senders', 'low_confidence', 'failed', 'awaiting_submitter', 'expired', 'recently_published', 'recently_decided'];

    public static function run(callable $fail): void
    {
        global $wpdb;
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = 'classify' . bin2hex(random_bytes(5));
        $now = gmdate('Y-m-d H:i:s');
        $contact = 'office-' . $suffix . '@example.test';
        $stranger = 'stranger-' . $suffix . '@example.test';
        $queue = Plugin::context()->reviewQueue();
        $check = static function (bool $ok, string $message) use ($fail, $wpdb): void {
            if (! $ok) {
                $fail('Queue classification: ' . $message . ($wpdb->last_error === '' ? '' : ' Database error: ' . $wpdb->last_error));
            }
        };
        $ids = ['parishes' => [], 'parish_contacts' => [], 'inbound_messages' => [], 'event_candidates' => []];
        $insert = static function (string $table, array $row) use ($wpdb, $base, $now, $check, &$ids): int {
            $check($wpdb->insert($base . $table, $row + ['created_at' => $now, 'updated_at' => $now]) === 1, 'could not insert into ' . $table . '.');

            return $ids[$table][] = (int) $wpdb->insert_id;
        };

        try {
            $check(array_sum($queue->counts(0, '', true, $suffix)) === 0, 'an empty queue must count nothing.');

            $parish = $insert('parishes', ['name' => 'Classification Parish ' . $suffix, 'slug' => $suffix]);
            $insert('parish_contacts', ['parish_id' => $parish, 'email' => $contact, 'trust' => 'verified']);
            // label => [sender, notes, fields, status, expected tab ('approval' is the main list, null is hidden)]
            $title = static fn (string $text): string => (string) json_encode(['title' => $text]);
            $cases = [
                'verified sender' => [$contact, '[]', $title('Église St “A”'), 'awaiting_approval', 'approval'],
                'unknown sender by note' => [$contact, '["other","unknown_sender"]', $title('AM/PM fete'), 'awaiting_approval', 'unknown_senders'],
                'sender who is not a contact' => [$stranger, '[]', $title('The "Big" fete'), 'awaiting_approval', 'unknown_senders'],
                'notes that are not JSON' => [$contact, 'unknown_sender', $title('Broken notes'), 'awaiting_approval', 'approval'],
                'notes that are missing' => [$contact, null, $title('No notes'), 'awaiting_approval', 'approval'],
                'a note that only quotes the word' => [$contact, (string) json_encode(['they wrote "unknown_sender" here']), $title('Quoted'), 'awaiting_approval', 'approval'],
                'fields that are not JSON' => [$contact, '[]', '{"title":', 'awaiting_approval', 'approval'],
                'duplicate of a candidate' => [$contact, '[]', '{"title":"D1","matched_candidate_id":58}', 'duplicate', 'failed'],
                'duplicate to resolve' => [$contact, '[]', '{"title":"D2","match_review_required":true}', 'duplicate', 'failed'],
                // Not written today, but publication is blocked on them, so they must stay visible and keep their files.
                'duplicate of candidate 0' => [$contact, '[]', '{"title":"D5","matched_candidate_id":0}', 'duplicate', 'failed'],
                'duplicate of candidate null' => [$contact, '[]', '{"title":"D6","matched_candidate_id":null}', 'duplicate', 'failed'],
                'duplicate with a text flag' => [$contact, '[]', '{"title":"D7","match_review_required":"false"}', 'duplicate', 'failed'],
                'duplicate with a null flag' => [$contact, '[]', '{"title":"D8","match_review_required":null}', 'duplicate', 'failed'],
                'duplicate that only quotes a key' => [$contact, '[]', $title('"matched_candidate_id":5'), 'duplicate', null],
                'duplicate already resolved' => [$contact, '[]', '{"title":"D3","match_review_required":false}', 'duplicate', null],
                'unchanged repeat' => [$contact, '[]', '{"title":"D4"}', 'duplicate', null],
                'duplicate that is not JSON' => [$contact, '[]', 'match_review_required', 'duplicate', null],
            ];
            foreach ($cases as $label => [, , $fields, $status, $tab]) {
                $decoded = json_decode($fields, true);
                $check($status !== 'duplicate' || ! is_array($decoded) || MatchReviewPolicy::requiresManualReview($decoded) === ($tab === 'failed'),
                    'the publication rule disagrees with this table on: ' . $label . '.');
            }
            $expected = [];
            $messages = [];
            $candidates = [];
            foreach ($cases as $label => [$sender, $notes, $fields, $status, $tab]) {
                $message = $insert('inbound_messages', ['source_id' => 1, 'external_id' => $suffix . '-' . count($messages),
                    'sender_email' => $sender, 'received_at' => '2020-01-01 00:00:00', 'retention_until' => '2020-02-01 00:00:00',
                    'raw_path' => hash('sha256', $suffix . $label) . '.eml', 'status' => 'parsed']);
                $messages[$label] = $message;
                $candidates[$label] = $insert('event_candidates', ['message_id' => $message, 'parish_id' => $parish,
                    'fields' => $fields, 'recurrence' => '{}', 'notes' => $notes, 'confidence' => 0.9, 'status' => $status]);
                $expected[$label] = $tab;
            }

            $actual = array_fill_keys(array_keys($cases), null);
            $label = array_flip($candidates);
            $waiting = array_column($queue->find('awaiting_approval', 0, '', true, $suffix, 50, 0), null, 'id');
            foreach ($waiting as $id => $row) {
                $actual[$label[$id]] = $row['category'];
            }
            foreach (self::TABS as $tab) {
                foreach ($queue->find($tab, 0, '', true, $suffix, 50, 0) as $row) {
                    $actual[$label[$row['id']]] = $tab;
                }
            }
            $check($actual === $expected, 'rows were filed as ' . json_encode($actual) . ', expected ' . json_encode($expected) . '.');

            $tabs = array_count_values(array_filter($expected));
            $counts = $queue->counts(0, '', true, $suffix);
            $check($counts['primary_approval'] === $tabs['approval'] && $counts['unknown_senders'] === $tabs['unknown_senders']
                && $counts['failed'] === $tabs['failed'], 'the tab counts do not match the rows: ' . json_encode($counts) . '.');

            // The title search reads the decoded text: accents, slashes and quotes, however the JSON escaped them.
            foreach (['Église St “A”' => 'verified sender', 'AM/PM fete' => 'unknown sender by note', 'The "Big" fete' => 'sender who is not a contact'] as $search => $wanted) {
                $found = array_column($queue->find('awaiting_approval', 0, '', true, $search, 50, 0), 'id');
                $check(in_array((string) $candidates[$wanted], array_map('strval', $found), true), 'searching for ' . $search . ' did not find its event.');
            }

            // Retention shares the "still to be resolved" test: files go only once no reviewer can need them.
            $store = new RetentionStore(new DatabaseConnection(), Plugin::context()->storage());
            $expired = $store->expiredMessageIds(min($messages) - 1, $now, $now, 100);
            $kept = array_keys(array_diff(array_intersect_key($messages, array_filter($cases, static fn (array $case): bool => $case[3] === 'duplicate')), $expired));
            $check($kept === array_keys(array_filter($cases, static fn (array $case): bool => $case[3] === 'duplicate' && $case[4] === 'failed')), 'retention kept the files of ' . json_encode($kept) . '.');
        } finally {
            foreach ($ids as $table => $rows) {
                foreach ($rows as $id) {
                    $wpdb->delete($base . $table, ['id' => $id]);
                }
            }
        }
    }
}
