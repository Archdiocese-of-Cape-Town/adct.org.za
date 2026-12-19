<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResultsParser;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Directory\PortalAccounts;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\MailboxSettingsValidator;
use ADCT\ParishIntake\Plugin;

require_once __DIR__ . '/JourneyCheck.php'; // JourneyCheckMailbox

/**
 * ADR 0029, E9 part B: (1) a reply to our confirmation email changes that draft and gets a fresh preview whose
 * link works while the old one is dead; (2) the follow-up job sends one reminder and expires an old confirmation
 * into the Expired tab; (3) an invited contact gets a portal account and "log out everywhere" ends its sessions.
 * Runs against the installed plugin, never lets mail leave the site, and cleans up after itself.
 */
final class ConfirmationFollowUpCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $now = gmdate('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(4));
        $marker = ucfirst(strtr($suffix, '0123456789', 'ghijklmnop'));
        $submitter = 'followup-office-' . $suffix . '@example.test';
        $invitee = 'followup-invitee-' . $suffix . '@example.test';
        $eventDay = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+21 days');
        $failures = [];
        $created = ['parish' => 0, 'source' => 0, 'messages' => [], 'raws' => [], 'users' => []];
        $check = static function (bool $ok, string $message) use (&$failures): void {
            if (! $ok) {
                $failures[] = 'Confirmation follow-ups: ' . $message;
            }
        };
        $capture = static fn ($pre, $arguments) => true; // Never let a test email leave the site.
        $runJob = static fn (Job $job) => $context->jobRunner()->run($job, true);
        $tokenIn = static function (string $body, ActionTokenPurpose $purpose) use ($context): ?string {
            preg_match_all('/adct_token=([A-Za-z0-9_-]{43})/', $body, $matches);
            foreach (array_unique($matches[1]) as $secret) {
                if ($context->actionTokenService()->inspect($secret)->binding?->purpose === $purpose) {
                    return $secret;
                }
            }
            return null;
        };
        $oldMode = get_option(TestModeSettings::TEST_MODE_OPTION);
        $oldAllowlist = get_option(TestModeSettings::ALLOWLIST_OPTION);
        update_option(TestModeSettings::TEST_MODE_OPTION, TestModeSettings::MODE_ENABLED);
        update_option(TestModeSettings::ALLOWLIST_OPTION, ['@example.test']);
        add_filter('pre_wp_mail', $capture, 10, 2);

        try {
            $wpdb->insert($base . 'parishes', ['name' => 'Follow-up Parish ' . $marker, 'slug' => 'followup-parish-' . $suffix,
                'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $created['parish'] = (int) $wpdb->insert_id;
            $context->contacts()->insertVerifiedIfMissing($created['parish'], $submitter, $now);
            $context->directoryVersions()->bump();
            $source = $context->sources()->save(new Source(0, null, SourceType::EMAIL,
                'followup-intake-' . $suffix . '@example.test', SourceRole::OFFICIAL, SourceStatus::ACTIVE));
            $created['source'] = $source->id;
            $context->mailboxes()->saveMailbox((new MailboxSettingsValidator())->validate([
                'label' => 'Follow-up mailbox', 'host' => 'imap.followup.example.test', 'port' => '993',
                'encryption' => 'ssl', 'username' => 'followup-intake-' . $suffix . '@example.test',
                'inbox_folder' => 'INBOX', 'processed_folder' => 'Processed', 'max_message_size_mb' => '15', 'active' => '1',
            ], 0, $source->id)->withIdentity(0, $source->id), $now);

            // Polls one raw message into this source and processes it; returns its inbound message id.
            $deliver = static function (string $raw, int $uid) use ($context, $source, $runJob, $wpdb, $base, &$created): int {
                $onlyThis = new class ($context->database(), $source->id) extends MailboxRepository {
                    public function __construct(DatabaseConnection $database, private readonly int $sourceId)
                    {
                        parent::__construct($database);
                    }

                    public function findActiveMailboxes(): array
                    {
                        return array_values(array_filter(parent::findActiveMailboxes(),
                            fn (MailboxSettings $settings): bool => $settings->sourceId === $this->sourceId));
                    }
                };
                $mailbox = new JourneyCheckMailbox([$uid => $raw]);
                $poll = new MailboxPollingJob($onlyThis, $context->inboundMessageStore(), $context->processedMailboxMessages(),
                    $context->storage(), $context->sourceHealth(), new RawMessageInspector(new AuthenticationResultsParser([])),
                    new AttachmentStoragePolicy(), new MessageContentHasher(), $context->clock(),
                    static fn (MailboxSettings $settings): string => 'not-a-real-password',
                    static fn (MailboxSettings $settings, string $password): MailboxInterface => $mailbox);
                $pollState = $context->jobStateStore()->load($poll->id());
                // Each delivery is a fresh poll: without this the source is not due again for its poll interval.
                $wpdb->update("{$base}sources", ['last_checked_at' => null], ['id' => $source->id]);
                try {
                    $result = $runJob($poll);
                    // Kept for the failure messages below: why a poll stored nothing is otherwise invisible in CI.
                    $created['polls'][] = ['uid' => $uid, 'status' => $result->status->name, 'items' => $result->itemsProcessed,
                        'error' => $result->errorMessage, 'job_error' => $context->jobStateStore()->load($poll->id())->lastErrorMessage,
                        'checkpoint' => $wpdb->get_var($wpdb->prepare("SELECT checkpoint FROM {$base}sources WHERE id = %d", $source->id)),
                        'source' => $wpdb->get_row($wpdb->prepare("SELECT status, last_error, consecutive_failures FROM {$base}sources WHERE id = %d", $source->id), ARRAY_A)];
                } finally {
                    $context->jobStateStore()->save($poll->id(), $pollState);
                }
                $row = (array) $wpdb->get_row($wpdb->prepare(
                    "SELECT id, raw_path FROM {$base}inbound_messages WHERE source_id = %d ORDER BY id DESC LIMIT 1", $source->id
                ), ARRAY_A);
                $id = (int) ($row['id'] ?? 0);
                $created['messages'][] = $id;
                $created['raws'][] = $row['raw_path'] ?? null;
                $processing = $context->inboundProcessingJob();
                $processing->prioritizeMessageIds([$id]);
                try {
                    $runJob($processing);
                } finally {
                    $processing->clearPrioritizedMessageIds();
                }
                return $id;
            };

            // 1. The original notice, its candidate and its confirmation email (with our own Message-ID).
            $raw = (string) @file_get_contents(WP_CONTENT_DIR . '/test-harness-fixtures/emails/single-event.eml');
            $raw = (string) preg_replace('/^Date: .*$/m', 'Date: ' . gmdate(DATE_RFC2822) . "\nMessage-ID: <followup-" . $suffix . '@example.test>', $raw, 1);
            $raw = str_replace(['events@example.test', '12/10/2026', 'Example Parish'],
                [$submitter, $eventDay->format('d/m/Y'), 'Follow-up Parish ' . $marker], $raw);
            $original = $deliver($raw, 7);
            for ($attempt = 0; $attempt < 3 && $wpdb->get_var($wpdb->prepare(
                "SELECT confirmation_status FROM {$base}inbound_messages WHERE id = %d", $original
            )) === null; ++$attempt) {
                $runJob($context->confirmationPreviewJob());
            }
            $runJob($context->mailQueueSenderJob());
            $preview = (array) $wpdb->get_row($wpdb->prepare(
                "SELECT message_id, body_text FROM {$base}mail_queue WHERE group_key = %s", 'confirmation:' . $original
            ), ARRAY_A);
            $candidate = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$base}event_candidates WHERE message_id = %d AND status = 'draft'", $original
            ));
            $oldToken = $tokenIn((string) ($preview['body_text'] ?? ''), ActionTokenPurpose::CONFIRM);
            $ourId = (string) ($preview['message_id'] ?? '');
            $check($candidate > 0 && $oldToken !== null && preg_match('/\A<adct-pi\.[a-f0-9]{32}@/', $ourId) === 1,
                'the notice did not produce a draft and a confirmation email with our own Message-ID.');

            // 2. The submitter replies with a new time; quoted text below must be ignored.
            $reply = "From: Parish Office <{$submitter}>\r\nTo: followup-intake-{$suffix}@example.test\r\n"
                . 'Subject: Re: Please review your event preview' . "\r\nDate: " . gmdate(DATE_RFC2822) . "\r\n"
                . "Message-ID: <followup-reply-{$suffix}@example.test>\r\nIn-Reply-To: {$ourId}\r\n"
                . "References: <followup-{$suffix}@example.test> {$ourId}\r\nMIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
                . 'Date: ' . $eventDay->format('d/m/Y') . "\r\nTime: 19:45\r\n\r\n"
                . "On Monday, Events wrote:\r\n> Date: 01/01/2030\r\n> Time: 06:00\r\n";
            $replyId = $deliver($reply, 8);
            $fields = json_decode((string) $wpdb->get_var($wpdb->prepare(
                "SELECT fields FROM {$base}event_candidates WHERE id = %d AND status = 'draft'", $candidate
            )), true);
            $check(($fields['event_time'] ?? null) === '19:45' && ($fields['event_date'] ?? null) === $eventDay->format('Y-m-d'),
                'the reply did not change the draft to 19:45: ' . wp_json_encode($fields) . ' reply message: ' . wp_json_encode($wpdb->get_row($wpdb->prepare(
                    "SELECT id, status, error, sender_email, is_auto_reply, auth_results FROM {$base}inbound_messages WHERE id = %d", $replyId
                ), ARRAY_A)) . ' original message: ' . wp_json_encode($wpdb->get_row($wpdb->prepare(
                    "SELECT id, status, confirmation_status, sender_email FROM {$base}inbound_messages WHERE id = %d", $original
                ), ARRAY_A)) . ' preview: ' . wp_json_encode([$ourId, $preview['message_id'] ?? null]) . ' polls: ' . wp_json_encode($created['polls'] ?? []) . ' reply audit: ' . wp_json_encode($wpdb->get_results($wpdb->prepare(
                    "SELECT action, details FROM {$base}audit_log WHERE subject_type = 'event_candidate' AND subject_id = %d ORDER BY id DESC LIMIT 3", $candidate
                ), ARRAY_A)));
            $check((int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$base}event_candidates WHERE message_id = %d", $replyId
            )) === 0, 'the reply was also read as a new event.');
            $check((int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$base}audit_log WHERE action = 'submitter_replied' AND subject_type = 'event_candidate' AND subject_id = %d",
                $candidate
            )) === 1, 'the reply was not audited.');
            $check($oldToken !== null && $context->actionTokenService()->inspect($oldToken)->status === ActionTokenStatus::EXPIRED,
                'the old confirm link still works after the details changed.');
            $fresh = (array) $wpdb->get_row($wpdb->prepare(
                "SELECT recipient, subject, body_text FROM {$base}mail_queue WHERE group_key = %s",
                'confirmation-reply:' . $original . ':' . $replyId
            ), ARRAY_A);
            $newToken = $tokenIn((string) ($fresh['body_text'] ?? ''), ActionTokenPurpose::CONFIRM);
            // The preview shows times as "7:45 pm" (ConfirmationRenderer).
            $check(($fresh['recipient'] ?? null) === $submitter && str_contains((string) ($fresh['body_text'] ?? ''), '7:45 pm')
                && $newToken !== null, 'no fresh preview with the new time and a confirm link went to the sender: '
                . wp_json_encode(['recipient' => $fresh['recipient'] ?? null, 'subject' => $fresh['subject'] ?? null,
                    'has_confirm_token' => $newToken !== null, 'body' => substr((string) ($fresh['body_text'] ?? ''), 0, 1500),
                    'queued_for_message' => $wpdb->get_col($wpdb->prepare(
                        "SELECT group_key FROM {$base}mail_queue WHERE group_key LIKE %s", 'confirmation-reply:' . $original . ':%'))]));
            $check(! str_contains((string) ($fresh['body_text'] ?? ''), 'Confirm all'),
                'the one-event updated preview offers Confirm all, which would confirm drafts it does not show.');

            // The fresh link confirms the changed draft (GET shows a page, POST acts).
            if ($newToken !== null) {
                $endpoint = $context->actionTokenEndpoint();
                $get = $endpoint->respond('GET', $newToken, '', '', '', '203.0.113.78');
                preg_match('/name="adct_token_nonce" value="([^"]+)"/', $get->body, $nonce);
                $endpoint->respond('POST', '', $newToken, 'perform', $nonce[1] ?? '', '203.0.113.78');
                $check($wpdb->get_var($wpdb->prepare("SELECT status FROM {$base}event_candidates WHERE id = %d", $candidate))
                    === 'awaiting_approval', 'the fresh preview link did not confirm the changed draft.');
            }

            // 3. Expiry and one reminder, on two seeded unanswered confirmations.
            $seed = static function (string $label, int $daysAgo) use ($wpdb, $base, $source, $submitter, $created, $eventDay, $marker, $context): array {
                $sentAt = gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400 - 600);
                $wpdb->insert($base . 'inbound_messages', ['source_id' => $source->id, 'external_id' => $label . '-' . $marker,
                    'sender_email' => $submitter, 'subject' => $label, 'received_at' => $sentAt, 'status' => 'parsed',
                    'confirmation_status' => 'sent', 'confirmation_sent_at' => $sentAt, 'created_at' => $sentAt, 'updated_at' => $sentAt]);
                $message = (int) $wpdb->insert_id;
                $wpdb->insert($base . 'event_candidates', ['message_id' => $message, 'parish_id' => $created['parish'],
                    'fields' => wp_json_encode(['title' => $label . ' ' . $marker, 'event_date' => $eventDay->format('Y-m-d'), 'event_time' => '10:00']),
                    'recurrence' => '{}', 'notes' => '[]', 'status' => 'draft', 'created_at' => $sentAt, 'updated_at' => $sentAt]);
                $candidate = (int) $wpdb->insert_id;
                $wpdb->insert($base . 'mail_queue', ['recipient' => $submitter, 'subject' => 'Please review your event preview',
                    'body_text' => 'x', 'priority' => 1, 'group_key' => 'confirmation:' . $message,
                    'message_id' => '<adct-pi.' . bin2hex(random_bytes(16)) . '@example.test>', 'status' => 'sent',
                    'sent_at' => $sentAt, 'created_at' => $sentAt, 'updated_at' => $sentAt]);
                $token = $context->actionTokenService()->issue(
                    new ActionTokenBinding(ActionTokenPurpose::CONFIRM, 'event_candidate', $candidate, $submitter),
                    new DateTimeImmutable('+30 days')
                )->token();
                return [$message, $candidate, $token];
            };
            [$oldMessage, $oldCandidate, $oldLink] = $seed('Expiry check', 11);
            [$dueMessage, $dueCandidate] = $seed('Reminder check', 4);
            $created['messages'][] = $oldMessage;
            $created['messages'][] = $dueMessage;
            $followUps = $context->jobScheduler()->findJob('confirmation_follow_ups');
            $check($followUps instanceof Job, 'the follow-up job is not registered with the scheduler.');
            if ($followUps instanceof Job) {
                $runJob($followUps);
                $runJob($followUps); // A second run must not send a second reminder.
            }
            $check($wpdb->get_var($wpdb->prepare("SELECT status FROM {$base}event_candidates WHERE id = %d", $oldCandidate)) === 'expired'
                && $context->actionTokenService()->inspect($oldLink)->status === ActionTokenStatus::EXPIRED,
                'the 11-day-old confirmation did not expire, or its link still works.');
            $expiredTab = $context->reviewQueue()->find('expired', 0, '', true, 'Expiry check ' . $marker, 10, 0);
            $check(array_map(static fn (array $row): int => (int) $row['id'], $expiredTab) === [$oldCandidate],
                'the expired event is not in the Expired tab of the review queue.');
            $reminders = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$base}mail_queue WHERE recipient = %s AND group_key LIKE %s",
                $submitter, 'confirmation-reminder:' . $dueMessage . ':%'
            ));
            $check($reminders === 1 && $wpdb->get_var($wpdb->prepare("SELECT status FROM {$base}event_candidates WHERE id = %d", $dueCandidate)) === 'draft',
                'the 4-day-old confirmation did not get exactly one reminder (' . $reminders . ').');

            // 4. Invite a contact to My events, then log them out everywhere.
            $context->contacts()->insertVerifiedIfMissing($created['parish'], $invitee, $now);
            $accounts = new PortalAccounts($context->contacts(), $context->magicLinkLoginRequestPage(), $context->actionTokenService(), $context->clock());
            $invited = $accounts->invite($invitee, 'Follow-up Invitee');
            $created['users'][] = $invited['wp_user_id'];
            $user = get_user_by('id', $invited['wp_user_id']);
            $check($invited['created'] && $user instanceof WP_User && (array) $user->roles === ['parish_contact']
                && (int) $wpdb->get_var($wpdb->prepare("SELECT wp_user_id FROM {$base}parish_contacts WHERE email = %s", $invitee)) === $invited['wp_user_id'],
                'the invitation did not create and link a portal-only account.');
            $check((int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$base}mail_queue WHERE recipient = %s AND subject = %s", $invitee, 'You are invited to My events'
            )) === 1, 'no invitation email was queued.');
            WP_Session_Tokens::get_instance($invited['wp_user_id'])->create(time() + 3600);
            $signedOut = $accounts->signOutEverywhere($invitee);
            $check(WP_Session_Tokens::get_instance($invited['wp_user_id'])->get_all() === [] && $signedOut['revoked_links'] >= 1,
                'log out everywhere left a session or an unused sign-in link.');
        } catch (Throwable $error) {
            $failures[] = 'Confirmation follow-ups: unexpected ' . get_class($error) . ': ' . $error->getMessage();
        } finally {
            remove_filter('pre_wp_mail', $capture, 10);
            update_option(TestModeSettings::TEST_MODE_OPTION, $oldMode);
            update_option(TestModeSettings::ALLOWLIST_OPTION, $oldAllowlist);
            self::cleanUp($created, $base, [$submitter, $invitee]);
        }

        if ($failures !== []) {
            $fail(implode("\n", $failures));
        }
    }

    /**
     * @param array{parish: int, source: int, messages: list<int>, raws: list<?string>, users: list<int>} $created
     * @param list<string> $recipients
     */
    private static function cleanUp(array $created, string $base, array $recipients): void
    {
        global $wpdb;
        $context = Plugin::context();
        foreach (array_filter($created['messages']) as $message) {
            foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT id FROM {$base}event_candidates WHERE message_id = %d", $message)) as $candidate) {
                $wpdb->delete($base . 'action_tokens', ['subject_type' => 'event_candidate', 'subject_id' => (int) $candidate]);
                $wpdb->delete($base . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => (int) $candidate]);
                $wpdb->delete($base . 'approval_notices', ['candidate_id' => (int) $candidate]);
            }
            $wpdb->delete($base . 'event_candidates', ['message_id' => $message]);
            $wpdb->delete($base . 'action_tokens', ['subject_type' => 'inbound_message', 'subject_id' => $message]);
            $wpdb->delete($base . 'attachments', ['message_id' => $message]);
            $wpdb->delete($base . 'inbound_messages', ['id' => $message]);
        }
        foreach (array_filter($created['raws']) as $raw) {
            try {
                $context->storage()->delete((string) $raw);
            } catch (Throwable) {
                // Already gone is fine.
            }
        }
        foreach ($recipients as $recipient) {
            $wpdb->delete($base . 'mail_queue', ['recipient' => $recipient]);
        }
        foreach ($created['users'] as $id) {
            $wpdb->delete($base . 'action_tokens', ['subject_type' => 'user', 'subject_id' => $id]);
            wp_delete_user($id);
        }
        if ($created['source'] > 0) {
            $wpdb->delete($base . 'mailboxes', ['source_id' => $created['source']]);
            $wpdb->delete($base . 'processed_mail_ownership', ['source_id' => $created['source']]);
            $wpdb->delete($base . 'sources', ['id' => $created['source']]);
        }
        if ($created['parish'] > 0) {
            $wpdb->delete($base . 'parish_contacts', ['parish_id' => $created['parish']]);
            $wpdb->delete($base . 'parishes', ['id' => $created['parish']]);
        }
        $context->directoryVersions()->bump();
    }
}
