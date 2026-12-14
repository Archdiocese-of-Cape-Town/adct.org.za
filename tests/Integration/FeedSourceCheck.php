<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Intake\Feeds\SourcePollingJob;
use ADCT\ParishIntake\Plugin;

/**
 * Phase 2 exit criterion (E11, ADR 0031): a calendar feed, served from a fixture file through pre_http_request,
 * queues its events for review; an approved one appears in the public listing; an unchanged feed (304) does
 * nothing; the feed cancelling it asks for a cancellation. A failing feed is recorded on the source and shown
 * on Health. No request leaves the site, and everything is cleaned up.
 */
final class FeedSourceCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = bin2hex(random_bytes(4));
        $stamp = gmdate('Y-m-d H:i:s');
        $zone = new DateTimeZone('Africa/Johannesburg');
        $day = (new DateTimeImmutable('tomorrow', $zone))->modify('+3 days');
        $goodUrl = 'https://calendar.example.test/feed-' . $suffix . '.ics';
        $badUrl = 'https://calendar.example.test/broken-' . $suffix . '.ics';
        $template = (string) @file_get_contents(WP_CONTENT_DIR . '/test-harness-fixtures/feeds/integration-calendar.ics');
        $failures = [];
        $check = static function (bool $ok, string $message) use (&$failures): void {
            if (! $ok) {
                $failures[] = 'Calendar sources: ' . $message;
            }
        };
        // The feed as served: version 1, or version 2 with the evening event cancelled.
        $version = 1;
        $sentValidator = '';
        $serve = static function ($pre, $args, $url) use (&$version, &$sentValidator, $template, $goodUrl, $badUrl, $suffix, $day) {
            $respond = static fn (int $code, string $body = '', array $headers = []): array => [
                'headers' => $headers, 'body' => $body, 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null,
            ];
            if ($url !== $goodUrl) {
                return $respond($url === $badUrl ? 500 : 404); // nothing leaves the site
            }
            $etag = '"v' . $version . '"';
            $sentValidator = (string) ($args['headers']['If-None-Match'] ?? '');
            if ($sentValidator === $etag) {
                return $respond(304);
            }

            return $respond(200, strtr($template, [
                '{SUFFIX}' => $suffix, '{DAY}' => $day->format('Ymd'), '{LATER_DAY}' => $day->modify('+7 days')->format('Ymd'),
                '{SEQUENCE}' => (string) ($version - 1), '{STATUS}' => $version === 1 ? 'CONFIRMED' : 'CANCELLED',
            ]), ['etag' => $etag]);
        };
        add_filter('pre_http_request', $serve, 10, 3);
        $users = [];
        $posts = [];
        $sources = [];
        $parish = 0;
        $originalUser = get_current_user_id();
        $candidates = static fn (int $sourceId): array => $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$base}event_candidates WHERE source_id = %d ORDER BY id ASC", $sourceId
        ), ARRAY_A) ?: [];

        try {
            $check($template !== '', 'the fixture calendar could not be read.');
            $check($context->jobScheduler()->findJob(SourcePollingJob::ID) instanceof SourcePollingJob, 'the polling job is not scheduled.');
            $wpdb->insert($base . 'parishes', [
                'name' => 'Fictional Feed Parish ' . $suffix, 'slug' => 'feed-parish-' . $suffix,
                'status' => 'active', 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $parish = (int) $wpdb->insert_id;
            $userId = wp_create_user('feed-reviewer-' . $suffix, wp_generate_password(28), 'feed-reviewer-' . $suffix . '@example.test');
            if (is_wp_error($userId)) {
                throw new RuntimeException('the reviewer could not be created.');
            }
            $users[] = (int) $userId;
            $reviewer = new WP_User((int) $userId);
            $reviewer->set_role('adct_pi_intake_reviewer');
            $source = $context->sources()->save(new Source(0, $parish, SourceType::ICS, $goodUrl, SourceRole::MONITORED));
            $sources[] = $source->id;

            // 1. A new feed: each upcoming event is queued for review, as plain text, and nothing is published.
            $check($context->feedPoller()->poll($source) === 2, 'the first poll did not queue both events.');
            $rows = $candidates($source->id);
            $evening = $rows[0] ?? [];
            $fields = json_decode((string) ($evening['fields'] ?? '{}'), true) ?: [];
            $check(count($rows) === 2 && ($evening['status'] ?? '') === 'awaiting_approval' && ($evening['source'] ?? '') === 'ics'
                && (int) ($evening['parish_id'] ?? 0) === $parish && ($evening['match_kind'] ?? '') === 'new',
                'the queued candidates are not awaiting approval for the source parish.');
            // The feed says 18:30 Johannesburg time; events are kept in the site's time zone (UTC under wp-env).
            $siteStart = (new DateTimeImmutable($day->format('Y-m-d') . ' 18:30', $zone))->setTimezone(wp_timezone());
            $check(($fields['event_date'] ?? '') === $siteStart->format('Y-m-d') && ($fields['event_time'] ?? '') === $siteStart->format('H:i')
                && ($fields['description'] ?? '') === 'Untrusted feed text.', 'the event was not read in the site time zone as plain text: '
                . wp_json_encode(['expected' => $siteStart->format('Y-m-d H:i'), 'fields' => $fields]));

            // 2. Unchanged: the stored ETag is sent back and the 304 changes nothing.
            $check($context->feedPoller()->poll($source) === 0 && $sentValidator === '"v1"' && count($candidates($source->id)) === 2,
                'an unchanged feed was not skipped with a conditional GET.');

            // 3. An approver approves it and it appears in the public listing.
            $id = (int) ($evening['id'] ?? 0);
            $decided = $context->reviewQueue()->decide($id, 'approve', $reviewer->ID, $reviewer->user_email, true);
            $eventId = $decided === 'decided' ? $context->candidatePublisher()->publish($id) : 0;
            if ($eventId > 0) {
                $posts[] = $eventId;
            }
            $check($eventId > 0, 'the approved calendar event was not published (' . $decided . ').');
            $check(str_contains(do_shortcode('[adct_events]'), esc_url((string) get_permalink($eventId))),
                'the approved calendar event is missing from the public listing.');

            // 4. The feed cancels it: a cancellation of the published event goes for review.
            $version = 2;
            $check($context->feedPoller()->poll($source) === 1, 'the cancelled event did not queue exactly one change.');
            $cancel = array_values(array_filter($candidates($source->id), static fn (array $row): bool => $row['match_kind'] === 'cancellation'))[0] ?? [];
            $check((int) ($cancel['match_event_id'] ?? 0) === $eventId && ($cancel['status'] ?? '') === 'awaiting_approval'
                && empty($cancel['approved_by']), 'the cancellation does not target the published event or skipped review.');
            $check(get_post_meta($eventId, 'status_flag', true) !== 'cancelled', 'the feed cancelled the event without approval.');

            // 5. A failing feed: the job records the error on the source, and Health shows it.
            $broken = $context->sources()->save(new Source(0, null, SourceType::ICS, $badUrl, SourceRole::MONITORED));
            $sources[] = $broken->id;
            $context->jobRunner()->run($context->jobScheduler()->findJob(SourcePollingJob::ID), true);
            $after = $context->sources()->findSource($broken->id);
            $check($after !== null && $after->consecutiveFailures === 1 && $after->lastError === 'The server answered HTTP 500.',
                'a failing feed was not recorded on its source.');
            $administrators = get_users(['role' => 'administrator', 'number' => 1]);
            wp_set_current_user((int) ($administrators[0]->ID ?? 0));
            ob_start();
            try {
                $context->healthPage()->render();
            } finally {
                $health = (string) ob_get_clean();
            }
            $check(str_contains($health, 'The server answered HTTP 500.'), 'Health does not show the failing feed\'s error.');

            // 6. ADR 0034: an older http:// row still loads; its poll fails on its own source and blocks nothing.
            $wpdb->insert($base . 'sources', [
                'parish_id' => null, 'type' => 'ics', 'identifier' => 'http://calendar.example.test/old-' . $suffix . '.ics', 'role' => 'monitored',
                'status' => 'active', 'trusted' => 0, 'poll_interval_minutes' => 1440, 'consecutive_failures' => 0,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $old = (int) $wpdb->insert_id;
            $sources[] = $old;
            $context->jobRunner()->run($context->jobScheduler()->findJob(SourcePollingJob::ID), true);
            $loaded = $context->sources()->findSource($old);
            $check($loaded !== null && $loaded->lastError === 'Only https addresses are fetched.' && $loaded->lastCheckedAt !== null,
                'an older http:// source did not load, or its failure was not recorded on it.');
        } catch (Throwable $failure) {
            $check(false, 'stopped: ' . $failure->getMessage());
        } finally {
            remove_filter('pre_http_request', $serve, 10);
            wp_set_current_user($originalUser);
            foreach ($posts as $postId) {
                $wpdb->delete($base . 'event_changes', ['event_id' => $postId]);
                wp_delete_post($postId, true);
            }
            foreach ($sources as $sourceId) {
                foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$base}event_candidates WHERE source_id = %d", $sourceId)) as $id) {
                    $wpdb->delete($base . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => (int) $id]);
                    $wpdb->delete($base . 'event_candidates', ['id' => (int) $id]);
                }
                $wpdb->delete($base . 'source_items', ['source_id' => $sourceId]);
                $wpdb->delete($base . 'sources', ['id' => $sourceId]);
            }
            if ($parish > 0) {
                $wpdb->delete($base . 'parishes', ['id' => $parish]);
            }
            foreach ($users as $id) {
                wp_delete_user($id);
            }
        }

        if ($failures !== []) {
            $fail(implode("\n", $failures));
        }
    }
}
