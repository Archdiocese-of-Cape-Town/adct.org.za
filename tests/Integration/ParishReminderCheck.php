<?php

declare(strict_types=1);

use ADCT\ParishIntake\Directory\FollowUpRepository;
use ADCT\ParishIntake\Directory\ParishReminderJob;
use ADCT\ParishIntake\Directory\ParishReminderSettings;
use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
use ADCT\ParishIntake\Plugin;

/**
 * E10 exit criterion (ADR 0030): an overdue parish with reminders on gets one queued reminder; one with its own
 * switch off, or any parish while the site switch is off, gets none. A message from a contact makes the parish
 * current again, so it leaves the overdue report. Never lets mail leave the site and cleans up after itself.
 */
final class ParishReminderCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = bin2hex(random_bytes(4));
        $now = gmdate('Y-m-d H:i:s');
        $longAgo = gmdate('Y-m-d H:i:s', time() - 60 * 86400);
        $failures = [];
        $check = static function (bool $ok, string $message) use (&$failures): void {
            if (! $ok) {
                $failures[] = 'Parish reminders: ' . $message;
            }
        };
        $capture = static fn ($pre, $arguments) => true; // Never let a test email leave the site.
        $oldMode = get_option(TestModeSettings::TEST_MODE_OPTION);
        $oldAllowlist = get_option(TestModeSettings::ALLOWLIST_OPTION);
        update_option(TestModeSettings::TEST_MODE_OPTION, TestModeSettings::MODE_ENABLED);
        update_option(TestModeSettings::ALLOWLIST_OPTION, ['@example.test']);
        add_filter('pre_wp_mail', $capture, 10, 2);
        $parishes = [];
        $contacts = [];
        // A long default cadence keeps every seeded parish out of this run; the two test parishes set their own.
        $job = static fn (bool $enabled): ParishReminderJob => new ParishReminderJob(
            $context->database(), $context->mailer(), $context->mailQueueRepository(), $context->followUps(),
            $context->auditLog(), $context->clock(), static fn (): ParishReminderSettings => new ParishReminderSettings($enabled, 365, 14)
        );
        $queued = static fn (string $email): int => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$base}mail_queue WHERE recipient = %s AND group_key LIKE %s", $email, 'parish-reminder:%'
        ));

        try {
            foreach (['on' => 1, 'off' => 0] as $name => $switch) {
                $wpdb->insert($base . 'parishes', [
                    'name' => 'Reminder Parish ' . $name . ' ' . $suffix, 'slug' => 'reminder-parish-' . $name . '-' . $suffix,
                    'expected_cadence_days' => 7, 'reminders_enabled' => $switch, 'last_received_at' => $longAgo,
                    'status' => 'active', 'created_at' => $longAgo, 'updated_at' => $now,
                ]);
                $parishes[$name] = (int) $wpdb->insert_id;
                $contacts[$name] = 'reminder-' . $name . '-' . $suffix . '@example.test';
                $wpdb->insert($base . 'parish_contacts', [
                    'parish_id' => $parishes[$name], 'email' => $contacts[$name], 'trust' => 'verified', 'verified_at' => $now,
                    'receives_reminders' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $check($context->jobScheduler()->findJob('parish_reminders') instanceof ParishReminderJob, 'the job is not scheduled');
            // Adding a contact is not an opt-in (ADR 0030 review fix): this one must never be reminded.
            $contacts['silent'] = 'reminder-silent-' . $suffix . '@example.test';
            $context->contactService()->link($parishes['on'], $contacts['silent']);

            $context->jobRunner()->run($job(false), true);
            $check($queued($contacts['on']) === 0, 'a reminder was queued while the site switch was off');

            $context->jobRunner()->run($job(true), true);
            $check($queued($contacts['on']) === 1, 'the overdue parish with reminders on got no reminder');
            $check($queued($contacts['off']) === 0, 'a parish with its own switch off got a reminder');
            $check($queued($contacts['silent']) === 0, 'a contact added without opting in got a reminder');
            $logged = $wpdb->get_row($wpdb->prepare(
                "SELECT kind, outcome FROM {$base}follow_ups WHERE parish_id = %d", $parishes['on']
            ), ARRAY_A);
            $check(($logged['kind'] ?? null) === FollowUpRepository::KIND_INACTIVITY_REMINDER && ($logged['outcome'] ?? null) === 'queued', 'the reminder was not logged as a follow-up');

            $context->jobRunner()->run($job(true), true);
            $check($queued($contacts['on']) === 1, 'a second run reminded the parish again within its period');

            $names = array_column($context->overdueParishesPage()->exportLines('name', false), 0);
            $check(in_array('Reminder Parish off ' . $suffix, $names, true), 'the overdue report misses an overdue parish');
            $context->parishActivity()->heardFrom($contacts['on'], new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $names = array_column($context->overdueParishesPage()->exportLines('name', false), 0);
            $check(! in_array('Reminder Parish on ' . $suffix, $names, true), 'a parish just heard from is still overdue');
            $seen = $wpdb->get_var($wpdb->prepare("SELECT last_seen_at FROM {$base}parish_contacts WHERE email = %s", $contacts['on']));
            $check(is_string($seen) && $seen >= $now, 'the contact was not marked as heard from');
        } finally {
            remove_filter('pre_wp_mail', $capture, 10);
            update_option(TestModeSettings::TEST_MODE_OPTION, $oldMode);
            update_option(TestModeSettings::ALLOWLIST_OPTION, $oldAllowlist);
            foreach ($contacts as $email) {
                $wpdb->delete($base . 'mail_queue', ['recipient' => $email]);
                $wpdb->delete($base . 'parish_contacts', ['email' => $email]);
            }
            foreach ($parishes as $id) {
                $wpdb->delete($base . 'follow_ups', ['parish_id' => $id]);
                $wpdb->delete($base . 'audit_log', ['subject_type' => 'parish', 'subject_id' => $id]);
                $wpdb->delete($base . 'parishes', ['id' => $id]);
            }
        }

        if ($failures !== []) {
            $fail(implode("\n", $failures));
        }
    }
}
