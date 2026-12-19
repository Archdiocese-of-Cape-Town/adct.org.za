<?php

declare(strict_types=1);

use ADCT\ParishIntake\Infra\Http\CallGate;
use ADCT\ParishIntake\Infra\Http\ProviderUsage;
use ADCT\ParishIntake\Plugin;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority;

/**
 * E12 (ADR 0032): a contact change whose date the AI filled in is refused even by the permissive publication
 * authority, for a verified contact; the same change without the AI mark gets past that rule. AI and OCR usage
 * is counted in the provider_usage table (real upserts) and shown on Health. Everything is cleaned up.
 */
final class AiProvenanceCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $suffix = bin2hex(random_bytes(4));
        $stamp = gmdate('Y-m-d H:i:s');
        $email = 'ai-contact-' . $suffix . '@example.test';
        $label = 'integration-' . $suffix;
        $cooldown = 'adct_parish_intake_ocr_backoff_until';
        $previousCooldown = get_option($cooldown, null);
        $parish = 0;
        $candidates = [];
        $failures = [];
        $check = static function (bool $ok, string $message) use (&$failures): void {
            if (! $ok) {
                $failures[] = 'AI provenance: ' . $message;
            }
        };

        try {
            $wpdb->insert($base . 'parishes', [
                'name' => 'Fictional AI Parish ' . $suffix, 'slug' => 'ai-parish-' . $suffix,
                'status' => 'active', 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $parish = (int) $wpdb->insert_id;
            $wpdb->insert($base . 'parish_contacts', [
                'parish_id' => $parish, 'email' => $email, 'trust' => 'verified', 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $publisher = new CandidatePublisher(
                $context->publicationStore(),
                $context->eventValidator(),
                new VerifiedContactPublicationAuthority(),
                $context->contacts()
            );
            $change = static function (array $aiFields) use ($context, $parish, $email, $stamp, &$candidates): int {
                $id = $context->candidates()->insert([
                    'parish_id' => $parish, 'block_index' => 0, 'match_kind' => 'update', 'match_event_id' => 987654321,
                    'status' => 'awaiting_approval', 'approved_by' => $email, 'approved_at' => $stamp, 'approved_via' => 'contact_change',
                    'fields' => wp_json_encode([
                        'title' => 'Sample AI event', 'event_date' => gmdate('Y-m-d', strtotime('+10 days')), 'event_time' => '10:00',
                        'parish_id' => $parish, 'ai_fields_filled' => $aiFields,
                    ]),
                    'created_at' => $stamp, 'updated_at' => $stamp,
                ]);
                $candidates[] = $id;

                return $id;
            };
            $refusal = static function (int $id) use ($publisher): string {
                try {
                    $publisher->publish($id);

                    return '';
                } catch (Throwable $failure) {
                    return $failure->getMessage();
                }
            };
            $check(
                str_contains($refusal($change(['event_date'])), 'requires a recorded dean, reviewer or self approval'),
                'a verified contact\'s change with an AI-filled date was not refused by the approval rule.'
            );
            $check(
                ! str_contains($refusal($change(['description'])), 'requires a recorded dean, reviewer or self approval'),
                'the same change without AI key fields was refused by the approval rule, so the check above proves nothing.'
            );

            // Usage: real upserts into one row, and a cooldown skip through a real gate.
            $usage = $context->providerUsage();
            $usage->record(CallGate::OCR, $label, '', ProviderUsage::CALLS);
            $usage->record(CallGate::OCR, $label, '', ProviderUsage::CALLS);
            $usage->record(CallGate::OCR, $label, '', ProviderUsage::TIMEOUTS);
            $gate = new CallGate($context->rateLimitStore(), $context->clock(), CallGate::OCR, 5, $usage);
            $gate->backOff(600);
            $check(! $gate->reserve($label), 'a cooling-down gate let a request through.');
            $rows = array_values(array_filter($usage->report(30), static fn (array $row): bool => $row['provider'] === $label));
            $check(
                count($rows) === 1 && $rows[0]['calls'] === 2 && $rows[0]['timeouts'] === 1 && $rows[0]['cooldown_skips'] === 1,
                'the usage counters were not added up in one row: ' . wp_json_encode($rows)
            );

            $hook = get_plugin_page_hookname('adct-parish-intake-health', 'adct-parish-intake');
            ob_start();
            try {
                do_action($hook);
            } finally {
                $html = (string) ob_get_clean();
            }
            $check(str_contains($html, 'AI and OCR usage') && str_contains($html, $label), 'the Health page does not show the usage report.');
        } catch (Throwable $failure) {
            $failures[] = 'AI provenance: ' . get_class($failure) . ': ' . $failure->getMessage();
        } finally {
            foreach ($candidates as $id) {
                $wpdb->delete($base . 'event_candidates', ['id' => $id]);
                $wpdb->delete($base . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => $id]);
            }
            if ($parish > 0) {
                $wpdb->delete($base . 'parish_contacts', ['parish_id' => $parish]);
                $wpdb->delete($base . 'parishes', ['id' => $parish]);
            }
            $wpdb->delete($base . 'provider_usage', ['provider' => $label]);
            $previousCooldown === null ? delete_option($cooldown) : update_option($cooldown, $previousCooldown, false);
        }

        foreach ($failures as $message) {
            $fail($message);
        }
    }
}
