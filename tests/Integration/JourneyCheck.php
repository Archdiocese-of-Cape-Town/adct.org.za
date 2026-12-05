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
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Mail\TestModeSettings;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\Imap\MailboxMoveReceipt;
use ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria;
use ADCT\ParishIntake\Intake\Imap\RawMailMessage;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Intake\MailboxSettingsValidator;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\WordPress\Events\EventPostType;
use ADCT\ParishIntake\WordPress\Plugin;

/**
 * The whole main journey, end to end, through the plugin's own jobs and token
 * handlers: a parish email lands in a mailbox, is polled, parsed, confirmed by
 * its sender, approved by the dean, and shows up in the public listing and the
 * ICS feed. The other checks each prove one link; this proves they connect.
 */
final class JourneyCheck
{
    /**
     * Seams the plugin lacks, worked around here. Each entry names what a
     * future refactor should expose so this check can drop its workaround.
     */
    public const KNOWN_GAPS = [
        // Context::mailboxFactory() and Context::mailboxPassword() are private and
        // unfiltered, so Plugin::context()->mailboxPollingJob() can only ever open a
        // real IMAP connection. The check builds a MailboxPollingJob from Context's
        // public collaborators with an in-memory mailbox instead; the composed job's
        // factory/password/authserv wiring itself is therefore not exercised here.
        'mailbox_factory_seam' => 'No filter or public seam for the mailbox factory used by mailboxPollingJob().',
    ];

    /** Known gaps that stop the journey; none today. Listing one skips the steps after it. */
    private const BLOCKING_GAPS = [];

    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $now = gmdate('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(4));
        $marker = ucfirst(strtr($suffix, '0123456789', 'ghijklmnop'));
        $parishName = 'Journey Parish ' . $marker;
        $submitter = 'journey-office-' . $suffix . '@example.test';
        $eventDay = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+21 days');
        $failures = [];
        $created = ['users' => [], 'deanery' => 0, 'parish' => 0, 'source' => 0, 'message' => 0,
            'raw' => null, 'candidate' => 0, 'event' => 0];
        $captured = [];
        $capture = static function ($pre, $arguments) use (&$captured) {
            $captured[] = $arguments;
            return true; // Never let a journey email leave the test site.
        };
        $note = static fn (string $text) => class_exists('WP_CLI') ? WP_CLI::log($text) : print($text . "\n");
        $require = static function (bool $ok, string $message): void {
            if (! $ok) {
                throw new JourneyCheckStop('Journey: ' . $message);
            }
        };
        $runJob = static fn (Job $job) => $context->jobRunner()->run($job, true);
        $tokenIn = static function (string $body, ActionTokenPurpose $purpose, array $subjects) use ($context): ?string {
            preg_match_all('/adct_token=([A-Za-z0-9_-]{43})/', $body, $matches);
            foreach (array_unique($matches[1]) as $secret) {
                $binding = $context->actionTokenService()->inspect($secret)->binding;
                if ($binding !== null && $binding->purpose === $purpose
                    && in_array([$binding->subjectType, $binding->subjectId], $subjects, true)) {
                    return $secret;
                }
            }
            return null;
        };
        // A POST as the emailed page would make it: GET for the nonce, then perform.
        $act = static function (string $secret) use ($context): array {
            $endpoint = $context->actionTokenEndpoint();
            $get = $endpoint->respond('GET', $secret, '', '', '', '203.0.113.77');
            preg_match('/name="adct_token_nonce" value="([^"]+)"/', $get->body, $nonce);
            return [$get, $endpoint->respond('POST', '', $secret, 'perform', $nonce[1] ?? '', '203.0.113.77')];
        };
        $candidateRow = static fn (int $id): array => (array) $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$base}event_candidates WHERE id = %d", $id
        ), ARRAY_A);
        $oldMode = get_option(TestModeSettings::TEST_MODE_OPTION);
        $oldAllowlist = get_option(TestModeSettings::ALLOWLIST_OPTION);
        $oldGet = $_GET;
        $oldUser = get_current_user_id();
        update_option(TestModeSettings::TEST_MODE_OPTION, TestModeSettings::MODE_ENABLED);
        update_option(TestModeSettings::ALLOWLIST_OPTION, ['@example.test']);
        add_filter('pre_wp_mail', $capture, 10, 2);

        try {
            foreach (self::BLOCKING_GAPS as $gap) {
                $note('Journey check skipped: known gap ' . $gap . ' (' . self::KNOWN_GAPS[$gap] . ').');
                return;
            }

            // Directory: a deanery with an active dean, and a parish whose office is a verified sender.
            $insert = static function (string $table, array $fields) use ($wpdb, $base, $require): int {
                $require($wpdb->insert($base . $table, $fields) === 1, 'could not create ' . $table . ': ' . $wpdb->last_error);
                return (int) $wpdb->insert_id;
            };
            $created['deanery'] = $insert('deaneries', ['name' => 'Journey deanery ' . $marker,
                'slug' => 'journey-deanery-' . $suffix, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $created['parish'] = $insert('parishes', ['name' => $parishName, 'slug' => 'journey-parish-' . $suffix,
                'deanery_id' => $created['deanery'], 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            $deanEmail = 'journey-dean-' . $suffix . '@example.test';
            $deanId = wp_create_user('journey-dean-' . $suffix, wp_generate_password(28), $deanEmail);
            $require(! is_wp_error($deanId), 'could not create the dean user.');
            $created['users'][] = (int) $deanId;
            (new WP_User((int) $deanId))->set_role('deanery_approver');
            $insert('deanery_approvers', ['deanery_id' => $created['deanery'], 'wp_user_id' => $deanId,
                'email' => $deanEmail, 'active' => 1, 'notify_mode' => 'each', 'created_at' => $now, 'updated_at' => $now]);
            $context->contacts()->insertVerifiedIfMissing($created['parish'], $submitter, $now);
            $context->directoryVersions()->bump();

            // 1. A realistic parish notice (the single-event fixture, moved into the future) in a mailbox.
            $raw = (string) @file_get_contents(WP_CONTENT_DIR . '/test-harness-fixtures/emails/single-event.eml');
            $require(str_contains($raw, 'events@example.test') && str_contains($raw, '12/10/2026')
                && str_contains($raw, 'Example Parish'), 'the single-event fixture is missing or has changed shape.');
            $raw = preg_replace('/^Date: .*$/m', 'Date: ' . gmdate(DATE_RFC2822)
                . "\nMessage-ID: <journey-" . $suffix . '@example.test>', $raw, 1);
            $raw = str_replace(['events@example.test', '12/10/2026', 'Example Parish'],
                [$submitter, $eventDay->format('d/m/Y'), $parishName], (string) $raw);
            $source = $context->sourceRegistry()->save(new Source(0, null, SourceType::EMAIL,
                'journey-intake-' . $suffix . '@example.test', SourceRole::OFFICIAL, SourceStatus::ACTIVE));
            $created['source'] = $source->id;
            $settings = (new MailboxSettingsValidator())->validate([
                'label' => 'Journey mailbox', 'host' => 'imap.journey.example.test', 'port' => '993',
                'encryption' => 'ssl', 'username' => 'journey-intake-' . $suffix . '@example.test',
                'inbox_folder' => 'INBOX', 'processed_folder' => 'Processed', 'max_message_size_mb' => '15',
                'active' => '1',
            ], 0, $source->id)->withIdentity(0, $source->id);
            $context->mailboxes()->saveMailbox($settings, $now);
            $mailbox = new JourneyCheckMailbox([7 => $raw]);

            // 2a. The poll job (see KNOWN_GAPS: built from Context's collaborators, fake factory).
            $onlyJourney = new class ($context->database(), $source->id) extends MailboxRepository {
                public function __construct(DatabaseConnectionInterface $database, private readonly int $sourceId)
                {
                    parent::__construct($database);
                }

                public function findActiveMailboxes(): array
                {
                    return array_values(array_filter(parent::findActiveMailboxes(),
                        fn (MailboxSettings $settings): bool => $settings->sourceId === $this->sourceId));
                }
            };
            $poll = new MailboxPollingJob($onlyJourney, $context->inboundMessageStore(),
                $context->processedMailboxMessages(), $context->storage(), $context->sourceHealth(),
                new RawMessageInspector(new AuthenticationResultsParser([])), new AttachmentStoragePolicy(),
                new MessageContentHasher(), $context->clock(),
                static fn (MailboxSettings $settings): string => 'journey-not-a-real-password',
                static fn (MailboxSettings $settings, string $password): MailboxInterface => $mailbox);
            // The fake shares the real job's id, so keep the real poll cursor out of its way.
            $pollState = $context->jobStateStore()->load($poll->id());
            try {
                $require($runJob($poll)->succeeded(), 'the poll job did not complete.');
            } finally {
                $context->jobStateStore()->save($poll->id(), $pollState);
            }
            $message = (array) $wpdb->get_row($wpdb->prepare(
                "SELECT id, raw_path, status, sender_email FROM {$base}inbound_messages WHERE source_id = %d", $source->id
            ), ARRAY_A);
            $created['message'] = (int) ($message['id'] ?? 0);
            $created['raw'] = $message['raw_path'] ?? null;
            $require($created['message'] > 0 && $message['status'] === 'received'
                && $message['sender_email'] === $submitter && $mailbox->moved === [7 => 'Processed'],
                'polling did not store the notice as received and move it to Processed.');

            // 2b. The processing job, prioritised on this message the way the Inbox reprocess does it.
            $processing = $context->inboundProcessingJob();
            $processing->prioritizeMessageIds([$created['message']]);
            try {
                $require($runJob($processing)->succeeded(), 'the processing job did not complete.');
            } finally {
                $processing->clearPrioritizedMessageIds();
            }
            $candidates = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT id FROM {$base}event_candidates WHERE message_id = %d", $created['message']
            ), ARRAY_A);
            $require(count($candidates) === 1, 'processing produced ' . count($candidates) . ' candidates, not one.');
            $created['candidate'] = (int) $candidates[0]['id'];
            $row = $candidateRow($created['candidate']);
            $fields = json_decode((string) $row['fields'], true);
            $require($row['status'] === 'draft' && (int) $row['parish_id'] === $created['parish']
                && ($fields['event_date'] ?? null) === $eventDay->format('Y-m-d')
                && ($fields['event_time'] ?? null) === '18:30',
                'the candidate is not a draft for the verified parish on the notice date: ' . wp_json_encode($row));

            // 3. The confirmation preview job queues the submitter's email; the queue sends it.
            $confirmationKey = 'confirmation:' . $created['message'];
            for ($attempt = 0; $attempt < 3 && $wpdb->get_var($wpdb->prepare(
                "SELECT confirmation_status FROM {$base}inbound_messages WHERE id = %d", $created['message']
            )) === null; ++$attempt) {
                $runJob($context->confirmationPreviewJob());
            }
            $runJob($context->mailQueueSenderJob());
            $confirmation = (array) $wpdb->get_row($wpdb->prepare(
                "SELECT recipient, status, body_text FROM {$base}mail_queue WHERE group_key = %s", $confirmationKey
            ), ARRAY_A);
            $require(($confirmation['recipient'] ?? null) === $submitter
                && in_array($confirmation['status'] ?? null, ['queued', 'sending', 'sent'], true),
                'no confirmation email was queued to the submitter: ' . wp_json_encode($confirmation));
            $sentToSubmitter = array_values(array_filter($captured,
                static fn (array $mail): bool => ($mail['to'] ?? null) === $submitter));
            if ($confirmation['status'] === 'sent') {
                $require($sentToSubmitter !== [], 'the queue marked the confirmation sent but wp_mail never saw it.');
            } else {
                $note('Journey: confirmation stayed ' . $confirmation['status'] . ' (hourly cap?); using the queued body.');
            }

            // 4. Confirm with the emailed token, as the page's POST does.
            $subjects = [['event_candidate', $created['candidate']], ['inbound_message', $created['message']]];
            $confirmToken = $tokenIn((string) $confirmation['body_text'], ActionTokenPurpose::CONFIRM, $subjects);
            $require($confirmToken !== null, 'the confirmation email carries no confirm link for this event.');
            if ($sentToSubmitter !== []) {
                $require(str_contains((string) $sentToSubmitter[0]['message'], $confirmToken),
                    'the delivered confirmation does not carry the queued confirm link.');
            }
            [$get, $post] = $act($confirmToken);
            $row = $candidateRow($created['candidate']);
            $require($get->statusCode === 200 && $post->statusCode === 200 && $row['status'] === 'awaiting_approval'
                && $row['confirmed_by'] === $submitter && $row['approved_by'] === null,
                'confirming did not move the candidate to awaiting approval (GET ' . $get->statusCode
                . ', POST ' . $post->statusCode . ', status ' . $row['status'] . ').');

            // 5. The approval notice job queues the dean's notice.
            $noticeJob = $context->jobScheduler()->findJob('queue_approval_notices');
            $require($noticeJob instanceof Job, 'the approval notice job is not registered with the scheduler.');
            $deanMailSql = $wpdb->prepare(
                "SELECT q.status, q.body_text FROM {$base}mail_queue q JOIN {$base}approval_notices n"
                . ' ON n.group_key = q.group_key AND n.recipient = q.recipient'
                . ' WHERE n.candidate_id = %d AND n.recipient = %s AND n.queued_at IS NOT NULL LIMIT 1',
                $created['candidate'], $deanEmail
            );
            for ($attempt = 0; $attempt < 3 && $wpdb->get_row($deanMailSql) === null; ++$attempt) {
                $runJob($noticeJob);
            }
            $deanMail = (array) $wpdb->get_row($deanMailSql, ARRAY_A);
            $require($deanMail !== [], 'no approval notice was queued for the dean.');
            $runJob($context->mailQueueSenderJob());

            // 6. Approve with the dean's token (POST), then find the event in public output.
            $approveToken = $tokenIn((string) $deanMail['body_text'], ActionTokenPurpose::APPROVE_EVENT,
                [['event_candidate', $created['candidate']]]);
            $require($approveToken !== null, 'the dean notice carries no approve link for this event.');
            [$get, $post] = $act($approveToken);
            $row = $candidateRow($created['candidate']);
            $created['event'] = (int) ($row['match_event_id'] ?? 0);
            $require($get->statusCode === 200 && $post->statusCode === 200 && $row['status'] === 'published'
                && $row['approved_via'] === 'dean' && $row['approved_by'] === $deanEmail && $created['event'] > 0,
                'the dean approval did not publish the event (POST ' . $post->statusCode . ', status ' . $row['status'] . ').');
            $eventPost = get_post($created['event']);
            $require($eventPost instanceof WP_Post && $eventPost->post_type === EventPostType::POST_TYPE
                && $eventPost->post_status === 'publish', 'the published event is not a public ' . EventPostType::POST_TYPE . ' post.');
            $require($wpdb->get_var($wpdb->prepare(
                "SELECT status FROM {$base}mail_queue WHERE recipient = %s AND group_key = %s",
                $submitter, 'approval-live:' . $created['candidate']
            )) !== null, 'the submitter was not told the event is live.');

            wp_set_current_user(0);
            $_GET = ['adct_period' => 'range', 'adct_from' => $eventDay->format('Y-m-d'),
                'adct_to' => $eventDay->format('Y-m-d'), 'adct_parish' => (string) $created['parish']];
            $listing = do_shortcode('[adct_events]');
            $require(str_contains($listing, esc_url((string) get_permalink($created['event']))),
                'the published event is missing from the public listing.');
            $feed = str_replace("\r\n ", '', $context->publicIcsFeed()->response((string) $created['parish'])['body']);
            $require(str_contains($feed, 'UID:adct-event-' . $created['event'] . '@'),
                'the published event is missing from the parish ICS feed.');
        } catch (JourneyCheckStop $stop) {
            $failures[] = $stop->getMessage();
        } catch (Throwable $error) {
            $failures[] = 'Journey: unexpected ' . get_class($error) . ': ' . $error->getMessage();
        } finally {
            remove_filter('pre_wp_mail', $capture, 10);
            $_GET = $oldGet;
            wp_set_current_user($oldUser);
            update_option(TestModeSettings::TEST_MODE_OPTION, $oldMode);
            update_option(TestModeSettings::ALLOWLIST_OPTION, $oldAllowlist);
            self::cleanUp($created, $base, $submitter, $deanEmail ?? '');
        }

        if ($failures !== []) {
            $fail(implode("\n", $failures));
        }
        $note('Whole journey passed: poll, parse, confirm, dean approval, listing and ICS feed.');
    }

    /** @param array<string, mixed> $created */
    private static function cleanUp(array $created, string $base, string $submitter, string $deanEmail): void
    {
        global $wpdb;
        $context = Plugin::context();
        if ($created['event'] > 0) {
            wp_delete_post($created['event'], true);
            $wpdb->delete($base . 'occurrences', ['event_id' => $created['event']]);
            $wpdb->delete($base . 'event_changes', ['event_id' => $created['event']]);
            $wpdb->delete($base . 'audit_log', ['subject_type' => 'event', 'subject_id' => $created['event']]);
        }
        if ($created['candidate'] > 0) {
            $groups = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT group_key FROM {$base}approval_notices WHERE candidate_id = %d", $created['candidate']
            ));
            foreach (array_merge($groups, ['approval-live:' . $created['candidate']]) as $group) {
                $wpdb->delete($base . 'mail_queue', ['group_key' => $group]);
            }
            $wpdb->delete($base . 'approval_notices', ['candidate_id' => $created['candidate']]);
            $wpdb->delete($base . 'action_tokens', ['subject_type' => 'event_candidate', 'subject_id' => $created['candidate']]);
            $wpdb->delete($base . 'audit_log', ['subject_type' => 'event_candidate', 'subject_id' => $created['candidate']]);
        }
        if ($created['message'] > 0) {
            $wpdb->delete($base . 'event_candidates', ['message_id' => $created['message']]);
            $wpdb->delete($base . 'mail_queue', ['group_key' => 'confirmation:' . $created['message']]);
            $wpdb->delete($base . 'action_tokens', ['subject_type' => 'inbound_message', 'subject_id' => $created['message']]);
            $wpdb->delete($base . 'attachments', ['message_id' => $created['message']]);
            $wpdb->delete($base . 'inbound_messages', ['id' => $created['message']]);
        }
        if (is_string($created['raw']) && $created['raw'] !== '') {
            try {
                $context->storage()->delete($created['raw']);
            } catch (Throwable) {
                // Already gone is fine.
            }
        }
        foreach (array_filter([$submitter, $deanEmail]) as $recipient) {
            $wpdb->delete($base . 'mail_queue', ['recipient' => $recipient]);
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
        if ($created['deanery'] > 0) {
            $wpdb->delete($base . 'deanery_approvers', ['deanery_id' => $created['deanery']]);
            $wpdb->delete($base . 'deaneries', ['id' => $created['deanery']]);
        }
        foreach ($created['users'] as $id) {
            wp_delete_user($id);
        }
        $context->directoryVersions()->bump();
    }
}

final class JourneyCheckStop extends RuntimeException
{
}

/** An in-memory IMAP mailbox: one INBOX of raw messages keyed by UID, and a record of moves. */
final class JourneyCheckMailbox implements MailboxInterface
{
    /** @var array<int, string> UID => destination folder */
    public array $moved = [];

    /** @param array<int, string> $inbox UID => raw RFC 822 message */
    public function __construct(private array $inbox)
    {
    }

    public function listFolders(): array
    {
        return ['INBOX', 'Processed'];
    }

    public function ensureFolder(string $folder): void
    {
    }

    public function uidValidity(?string $folder = null): int
    {
        return 4242;
    }

    public function uidNext(string $folder): int
    {
        return max(array_keys($this->inbox) ?: [0]) + 1;
    }

    public function search(MailboxSearchCriteria $criteria): array
    {
        return array_values(array_filter(array_keys($this->inbox),
            static fn (int $uid): bool => $uid > (int) $criteria->afterUid));
    }

    public function searchFolder(MailboxSearchCriteria $criteria, string $folder): array
    {
        return [];
    }

    public function fetch(int $uid): RawMailMessage
    {
        $raw = $this->inbox[$uid] ?? throw new RuntimeException('No such UID in the journey mailbox.');

        return new RawMailMessage($uid, $raw, strlen($raw), new DateTimeImmutable('now', new DateTimeZone('UTC')), []);
    }

    public function move(int $uid, string $folder): void
    {
        unset($this->inbox[$uid]);
        $this->moved[$uid] = $folder;
    }

    public function moveWithReceipt(int $uid, string $folder): ?MailboxMoveReceipt
    {
        $this->move($uid, $folder);

        return null;
    }

    public function delete(int $uid, string $folder): void
    {
        unset($this->inbox[$uid]);
    }

    public function markSeen(int $uid): void
    {
    }

    public function close(): void
    {
    }
}
