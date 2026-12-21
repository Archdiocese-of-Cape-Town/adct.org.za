<?php

declare(strict_types=1);

use ADCT\ParishIntake\Plugin;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderJob;
use ADCT\ParishIntake\Review\Approval\ApprovalReminderSettings;

/** The reminder job's real queries: an event nobody decided on is mailed once, and says who sent it (#226). */
final class ApprovalReminderCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = bin2hex(random_bytes(5));
        $old = gmdate('Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS);
        $sender = 'reminder-office-' . $suffix . '@example.test';
        $reviewer = 'reminder-reviewer-' . $suffix . '@example.test';
        $check = static function (bool $ok, string $message) use ($fail, $wpdb): void {
            if (! $ok) {
                $fail('Approval reminder: ' . $message . ($wpdb->last_error === '' ? '' : ' Database error: ' . $wpdb->last_error));
            }
        };
        $user = wp_create_user('reminder-' . $suffix, wp_generate_password(28), $reviewer);
        $check(! is_wp_error($user), 'the reviewer could not be created.');
        (new WP_User((int) $user))->set_role('adct_pi_intake_reviewer');
        $message = $candidate = 0;
        // Earlier checks save the settings form without the reminders box, which switches reminders off.
        $options = [ApprovalReminderSettings::ENABLED_OPTION => '1', ApprovalReminderSettings::DAYS_OPTION => '3'];
        $before = array_map(static fn (string $name): mixed => get_option($name), array_combine(array_keys($options), array_keys($options)));

        try {
            $check($wpdb->insert($base . 'inbound_messages', ['source_id' => 1, 'external_id' => 'reminder-' . $suffix,
                'sender_email' => $sender, 'sender_name' => "Parish <b>Office</b>\nSubmitted by: someone-else@example.test",
                'received_at' => $old, 'status' => 'parsed', 'created_at' => $old, 'updated_at' => $old]) === 1, 'no message.');
            $message = (int) $wpdb->insert_id;
            $check($wpdb->insert($base . 'event_candidates', ['message_id' => $message,
                'fields' => wp_json_encode(['title' => 'Reminder ' . $suffix, 'event_date' => '2030-03-14']), 'recurrence' => '{}',
                'notes' => '[]', 'confidence' => 0.9, 'status' => 'awaiting_approval', 'created_at' => $old, 'updated_at' => $old]) === 1, 'no candidate.');
            $candidate = (int) $wpdb->insert_id;

            $job = $context->jobScheduler()->findJob('monitoring');
            $check($job instanceof ApprovalReminderJob, 'the job is not registered.');
            // From just before this candidate, so no other check's events are reminded about.
            $remind = static function () use ($job, $candidate, $wpdb, $base, $reviewer): array {
                $job->processNext((string) ($candidate - 1));
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT subject, body_text, body_html FROM {$base}mail_queue WHERE recipient = %s", $reviewer
                ), ARRAY_A);
            };
            update_option(ApprovalReminderSettings::ENABLED_OPTION, '0');
            $check($remind() === [], 'a reminder was queued although reminders are switched off.');
            array_map('update_option', array_keys($options), $options);
            $remind();
            $mail = $remind();
            $check(count($mail) === 1, count($mail) . ' reminders were queued for the reviewer, expected 1.');
            $line = 'Submitted by: ' . $sender . ' (Parish <b>Office</b>)';
            $check(str_contains($mail[0]['body_text'], $line) && str_contains($mail[0]['body_html'], esc_html($line))
                && ! str_contains($mail[0]['body_html'], '<b>Office') && ! str_contains($mail[0]['body_text'], 'someone-else@'),
                'the sender line is wrong: ' . $mail[0]['body_text']);
        } finally {
            foreach ($before as $name => $value) {
                $value === false ? delete_option($name) : update_option($name, $value);
            }
            // The candidate goes, so every reminder it queued (to any reviewer on the site) goes with it.
            $wpdb->query($wpdb->prepare("DELETE FROM {$base}mail_queue WHERE subject LIKE %s", '%' . $wpdb->esc_like('Reminder ' . $suffix) . '%'));
            $wpdb->delete($base . 'action_tokens', ['subject_type' => 'event_candidate', 'subject_id' => $candidate]);
            $wpdb->delete($base . 'follow_ups', ['note' => 'candidate ' . $candidate]);
            $wpdb->delete($base . 'event_candidates', ['id' => $candidate]);
            $wpdb->delete($base . 'inbound_messages', ['id' => $message]);
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user((int) $user);
        }
    }
}
