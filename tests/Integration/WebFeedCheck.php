<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Plugin;

/**
 * Phase 3 exit criterion (E13, ADR 0033): a parish website's RSS feed, served through pre_http_request, produces
 * a "found on X, publish?" email to the parish's verified contact; their Yes (GET shows a page, POST acts) moves
 * the event to approval without approving it; a reviewer approves and it publishes; the same post on a second
 * site is linked to the published event, not queued again. A Facebook source fails with "not configured".
 * Nothing leaves the site and everything is cleaned up.
 */
final class WebFeedCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = bin2hex(random_bytes(4));
        $stamp = gmdate('Y-m-d H:i:s');
        $day = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+20 days');
        $urls = ['https://www.parish-' . $suffix . '.example.test/feed/', 'https://news-' . $suffix . '.example.test/feed/'];
        $contact = 'office-' . $suffix . '@example.test';
        $title = 'Feast Day Mass ' . strtr($suffix, '0123456789', 'ghijklmnop'); // no digits for the parser to read as a time
        $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Parish news</title>'
            . '<item><title>' . $title . '</title><link>https://www.parish-' . $suffix . '.example.test/news/feast</link>'
            . '<guid isPermaLink="false">post-' . $suffix . '</guid><pubDate>' . gmdate('D, d M Y H:i:s') . ' +0000</pubDate>'
            . '<description><![CDATA[<p>Join us for the ' . $title . ' on ' . $day->format('l j F Y') . ' at 10:00.</p>]]></description></item>'
            . '</channel></rss>';
        $failures = [];
        $check = static function (bool $ok, string $message) use (&$failures): void {
            if (! $ok) {
                $failures[] = 'Web feed sources: ' . $message;
            }
        };
        $serve = static function ($pre, $args, $url) use ($urls, $rss) {
            $ok = in_array($url, $urls, true);

            return ['headers' => [], 'body' => $ok ? $rss : '', 'response' => ['code' => $ok ? 200 : 404, 'message' => ''], 'cookies' => [], 'filename' => null];
        };
        add_filter('pre_http_request', $serve, 10, 3);
        $users = [];
        $posts = [];
        $sources = [];
        $parish = 0;
        $candidates = static fn (int $sourceId): array => $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$base}event_candidates WHERE source_id = %d ORDER BY id ASC", $sourceId
        ), ARRAY_A) ?: [];

        try {
            $wpdb->insert($base . 'parishes', ['name' => 'Fictional Web Parish ' . $suffix, 'slug' => 'web-parish-' . $suffix, 'status' => 'active', 'created_at' => $stamp, 'updated_at' => $stamp]);
            $parish = (int) $wpdb->insert_id;
            $wpdb->insert($base . 'parish_contacts', ['parish_id' => $parish, 'email' => $contact, 'trust' => 'verified', 'verified_at' => $stamp, 'receives_reminders' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
            $userId = wp_create_user('web-reviewer-' . $suffix, wp_generate_password(28), 'web-reviewer-' . $suffix . '@example.test');
            if (is_wp_error($userId)) {
                throw new RuntimeException('the reviewer could not be created.');
            }
            $users[] = (int) $userId;
            $reviewer = new WP_User((int) $userId);
            $reviewer->set_role('adct_pi_intake_reviewer');
            $first = $context->sources()->save(new Source(0, $parish, SourceType::RSS, $urls[0], SourceRole::MONITORED));
            $sources[] = $first->id;

            // 1. The feed's event becomes a draft and the parish contact is asked "found on X, publish?".
            $check($context->feedPoller()->poll($first) === 1, 'the first poll did not find exactly one event.');
            $row = $candidates($first->id)[0] ?? [];
            $id = (int) ($row['id'] ?? 0);
            $check(($row['status'] ?? '') === 'draft' && ($row['source'] ?? '') === 'rss' && (int) ($row['parish_id'] ?? 0) === $parish,
                'the found event is not a draft of the source parish.');
            $mail = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$base}mail_queue WHERE group_key = %s", 'found-on:' . $first->id . ':' . $id), ARRAY_A) ?: [];
            $check(($mail['recipient'] ?? '') === $contact && str_starts_with((string) ($mail['subject'] ?? ''), 'Found on parish-' . $suffix . '.example.test: publish it?'),
                'the "found on" email was not queued to the verified contact.');

            // 2. The contact says yes: GET is read-only, POST confirms; it waits for an approver.
            $endpoint = $context->actionTokenEndpoint();
            $secret = $context->actionTokenService()->issue(new ActionTokenBinding(ActionTokenPurpose::CONFIRM, 'event_candidate', $id, $contact))->token();
            $get = $endpoint->respond('GET', $secret, '', '', '', '203.0.113.31');
            preg_match('/name="adct_token_nonce" value="([^"]+)"/', $get->body, $match);
            $check($get->statusCode === 200 && str_contains($get->body, 'Publish this event?')
                && $wpdb->get_var($wpdb->prepare("SELECT status FROM {$base}event_candidates WHERE id = %d", $id)) === 'draft', 'GET changed the event or did not ask to publish.');
            $post = $endpoint->respond('POST', '', $secret, 'perform', $match[1] ?? '', '203.0.113.31');
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$base}event_candidates WHERE id = %d", $id), ARRAY_A) ?: [];
            $check($post->statusCode === 200 && ($row['status'] ?? '') === 'awaiting_approval' && ($row['confirmed_by'] ?? '') === $contact
                && ($row['approved_by'] ?? null) === null, 'the parish\'s yes did not confirm the event, or approved it.');

            // 3. A reviewer approves it and it publishes.
            $decided = $context->reviewQueue()->decide($id, 'approve', $reviewer->ID, $reviewer->user_email, true);
            $eventId = $decided === 'decided' ? $context->candidatePublisher()->publish($id) : 0;
            if ($eventId > 0) {
                $posts[] = $eventId;
            }
            $check($eventId > 0, 'the confirmed web feed event was not published (' . $decided . ').');

            // 4. The same post on another site is linked to the published event, not queued again.
            $second = $context->sources()->save(new Source(0, $parish, SourceType::RSS, $urls[1], SourceRole::MONITORED));
            $sources[] = $second->id;
            $check($context->feedPoller()->poll($second) === 0 && $candidates($second->id) === [], 'a repeat from a second site was queued again.');
            $item = $wpdb->get_row($wpdb->prepare("SELECT status, event_id FROM {$base}source_items WHERE source_id = %d", $second->id), ARRAY_A) ?: [];
            $check(($item['status'] ?? '') === 'linked' && (int) ($item['event_id'] ?? 0) === $eventId, 'the repeat was not linked to the published event.');

            // 5. Facebook is registered but not configured, and never polled.
            $facebook = $context->sources()->save(new Source(0, $parish, SourceType::FACEBOOK_PAGE, 'https://www.facebook.com/parish-' . $suffix, SourceRole::MONITORED));
            $sources[] = $facebook->id;
            try {
                $context->feedPoller()->poll($facebook);
                $check(false, 'a Facebook source was polled.');
            } catch (RuntimeException $failure) {
                $check(str_contains($failure->getMessage(), 'not configured'), 'the Facebook source did not say it is not configured.');
            }
            $due = array_map(static fn (Source $source): int => $source->id, $context->sources()->findDueFeeds($facebook->id - 1, 5));
            $check(! in_array($facebook->id, $due, true), 'the polling job would select a Facebook source.');
        } catch (Throwable $failure) {
            $check(false, 'stopped: ' . $failure->getMessage());
        } finally {
            remove_filter('pre_http_request', $serve, 10);
            foreach ($posts as $postId) {
                $wpdb->delete($base . 'event_changes', ['event_id' => $postId]);
                $wpdb->delete($base . 'audit_log', ['subject_type' => 'event', 'subject_id' => $postId]);
                wp_delete_post($postId, true);
            }
            foreach ($sources as $sourceId) {
                foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$base}event_candidates WHERE source_id = %d", $sourceId)) as $candidateId) {
                    $wpdb->delete($base . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => (int) $candidateId]);
                    $wpdb->delete($base . 'event_candidates', ['id' => (int) $candidateId]);
                }
                $wpdb->query($wpdb->prepare("DELETE FROM {$base}mail_queue WHERE group_key LIKE %s", 'found-on:' . $sourceId . ':%'));
                $wpdb->delete($base . 'source_items', ['source_id' => $sourceId]);
                $wpdb->delete($base . 'sources', ['id' => $sourceId]);
            }
            if ($parish > 0) {
                $wpdb->delete($base . 'parish_contacts', ['parish_id' => $parish]);
                $wpdb->delete($base . 'parishes', ['id' => $parish]);
            }
            foreach ($users as $userId) {
                wp_delete_user($userId);
            }
        }

        if ($failures !== []) {
            $fail(implode("\n", $failures));
        }
    }
}
