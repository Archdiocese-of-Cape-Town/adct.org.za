<?php

declare(strict_types=1);

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ingestion\AuthenticationResultsParser;
use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use ADCT\ParishIntake\Core\Ingestion\RawMessageInspector;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobLock;
use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\MailboxPollingJob;
use ADCT\ParishIntake\Intake\MailboxRepository;
use ADCT\ParishIntake\Intake\MailboxSettings;
use ADCT\ParishIntake\Ops\HealthPage;
use ADCT\ParishIntake\Ops\ScheduledJobsPage;
use ADCT\ParishIntake\Plugin;

require_once __DIR__ . '/JourneyCheck.php'; // JourneyCheckMailbox

/**
 * #264, #266: a mailbox saved on its own screen is due again ten minutes after a check, an interval someone chose is
 * kept, and Check now and Run now read a mailbox before its interval but say so when they could not. The pages, job,
 * runner and database are real; the mailbox is in memory and no email is sent.
 */
final class MailboxTimingCheck
{
    public static function run(callable $fail): void
    {
        global $wpdb;
        $context = Plugin::context();
        $base = $wpdb->prefix . 'adct_pi_';
        $address = 'timing-' . bin2hex(random_bytes(5)) . '@example.test';
        $check = static function (bool $ok, string $message) use ($fail, $wpdb): void {
            if (! $ok) {
                $fail('Mailbox timing: ' . $message . ($wpdb->last_error === '' ? '' : ' Database error: ' . $wpdb->last_error));
            }
        };
        $old = [$_GET, $_POST, $_REQUEST, get_current_user_id()];
        $states = [];
        foreach (['poll_mailboxes', 'process_inbound_messages', 'send_mail'] as $id) {
            $states[$id] = $context->jobStateStore()->load($id);
        }
        $lock = new JobLock(new DatabaseConnection());
        $token = null;
        $sourceId = 0;
        $admin = wp_create_user(strstr($address, '@', true), wp_generate_password(28), 'admin-' . $address);
        $check(! is_wp_error($admin), 'the administrator could not be created.');
        (new WP_User((int) $admin))->set_role('administrator');
        wp_set_current_user((int) $admin);

        try {
            // #264: the real Add mailbox form.
            $save = static function (int $mailboxId) use ($context, $address): array {
                return self::redirectOf([$context->mailboxesPage(), 'handleSaveMailbox'], [
                    'mailbox_id' => (string) $mailboxId, 'label' => 'Timing', 'host' => 'imap.timing.example.test', 'port' => '993',
                    'encryption' => 'ssl', 'username' => $address, 'inbox_folder' => 'INBOX', 'processed_folder' => 'Processed',
                    'max_message_size_mb' => '15', 'active' => '1',
                    'mailbox_nonce' => wp_create_nonce('adct_pi_mailbox_save_' . $mailboxId),
                ]);
            };
            $mailboxId = (int) ($save(0)['mailbox_id'] ?? 0);
            $source = $context->sources()->findGlobalEmailSource(SourceType::normalizeIdentifier(SourceType::EMAIL, $address));
            $sourceId = $source->id ?? 0;
            $check($mailboxId > 0 && $source?->pollIntervalMinutes === 10, 'a new mailbox must be due every 10 minutes, not ' . var_export($source?->pollIntervalMinutes, true) . '.');

            $only = new class (new DatabaseConnection(), $sourceId) extends MailboxRepository {
                public function __construct(DatabaseConnection $database, private readonly int $sourceId)
                {
                    parent::__construct($database);
                }

                public function findActiveMailboxes(): array
                {
                    return $this->only(parent::findActiveMailboxes());
                }

                public function findAllMailboxes(): array
                {
                    return $this->only(parent::findAllMailboxes());
                }

                private function only(array $mailboxes): array
                {
                    return array_values(array_filter($mailboxes, fn (MailboxSettings $settings): bool => $settings->sourceId === $this->sourceId));
                }
            };
            $opened = 0;
            $broken = false;
            $poll = new MailboxPollingJob($only, $context->inboundMessageStore(), $context->processedMailboxMessages(), $context->storage(),
                $context->sourceHealth(), new RawMessageInspector(new AuthenticationResultsParser([])), new AttachmentStoragePolicy(),
                new MessageContentHasher(), $context->clock(), static fn (): string => 'not-a-real-password',
                static function () use (&$opened, &$broken): MailboxInterface {
                    ++$opened;
                    return $broken ? throw new RuntimeException('The synthetic mailbox is down.') : new JourneyCheckMailbox([]);
                });
            $idle = static fn (string $id): Job => new class ($id, $id, 60) extends Job {
                public function processNext(?string $checkpoint): ?JobStepResult
                {
                    return null;
                }
            };
            $scheduler = new JobScheduler([$poll, $idle('process_inbound_messages'), $idle('send_mail')], $context->jobRunner(), $context->jobStateStore(), $context->clock());
            $health = new HealthPage($scheduler, $context->jobRunner(), $context->jobStateStore(), $context->sources(), $context->mailboxes(),
                $context->inboundMessages(), $context->mailer(), $context->deaneries(), $context->healthAlerts(), $context->clock(), $context->reviewQueue(...));
            $jobs = new ScheduledJobsPage($scheduler, $context->jobRunner(), $context->jobStateStore());
            $checkNow = static function () use ($health): array {
                $query = self::redirectOf([$health, 'handleCheckNow'], ['_wpnonce' => wp_create_nonce('adct_pi_health_check_now')]);
                return [$query, self::htmlOf([$health, 'render'], $query)];
            };
            $runNow = static function () use ($jobs): array {
                $query = self::redirectOf([$jobs, 'handleRunNow'], ['job_id' => 'poll_mailboxes', '_wpnonce' => wp_create_nonce('adct_pi_run_job_poll_mailboxes')]);
                return [$query, self::htmlOf([$jobs, 'renderResultNotice'], $query)];
            };
            // What cron does: the runner without the manual trigger.
            $cron = static function () use ($context, $poll, &$opened): int {
                $before = $opened;
                $context->jobRunner()->run($poll, true, null, null, 'cron');
                return $opened - $before;
            };
            $set = static fn (array $fields) => $wpdb->update($base . 'sources', $fields, ['id' => $sourceId]);
            $ago = static fn (int $minutes): string => gmdate('Y-m-d H:i:s', time() - $minutes * 60);

            $check($cron() === 1, 'a new mailbox must be read by the first run.');
            $check($cron() === 0, 'cron must not read a mailbox again inside its interval.');
            $set(['last_checked_at' => $ago(10)]);
            $check($cron() === 1, 'a new mailbox must be due again ten minutes after a successful check.');

            // An interval someone chose survives saving the mailbox again, and cron honours it.
            $set(['poll_interval_minutes' => 1440]);
            $save($mailboxId);
            $check($context->sources()->findSource($sourceId)?->pollIntervalMinutes === 1440, 'saving a mailbox changed the interval of its source.');
            $set(['last_checked_at' => $ago(60)]);
            $check($cron() === 0, 'cron must honour a 24-hour interval.');

            // #266: both buttons read the mailbox before its interval and say that they did.
            $before = $opened;
            [$query, $html] = $checkNow();
            $check($opened === $before + 1 && ($query['mailboxes'] ?? '') === '1-0-0-0-0' && str_contains($html, '1 mailbox was checked.'), 'Check now did not check the mailbox: ' . json_encode($query));
            [$query, $html] = $runNow();
            $check($opened === $before + 2 && str_contains($html, '1 mailbox was checked.') && str_contains($html, 'notice-success'), 'Run now did not check the mailbox: ' . $html);
            $check($cron() === 0, 'a manual check must not shorten the interval cron honours.');

            // A failed check, then its waiting time: neither may read as a check.
            $broken = true;
            [, $html] = $runNow();
            $check($opened === $before + 3 && str_contains($html, 'No mailbox was checked. 1 could not be read') && ! str_contains($html, 'notice-success'), 'a failed check was not reported: ' . $html);
            $broken = false;
            [, $html] = $checkNow();
            $check($opened === $before + 3 && str_contains($html, 'No mailbox was checked. 1 not checked: waiting to try again'), 'a mailbox waiting to retry was read or reported as checked.');

            // Switched off, then somebody else's run in progress.
            $set(['consecutive_failures' => 0, 'status' => 'paused']);
            [, $html] = $runNow();
            $check($opened === $before + 3 && str_contains($html, 'No mailbox was checked. 1 not checked: the mailbox is switched off'), 'a paused source was read or reported as checked: ' . $html);
            $set(['status' => 'active']);
            $token = $lock->acquire('poll_mailboxes', $context->clock()->now(), 180);
            $check($token !== null, 'the job lock could not be taken.');
            [$query, $html] = $checkNow();
            $check($opened === $before + 3 && ! isset($query['mailboxes']) && str_contains($html, 'No mailbox was checked: another run is already in progress.'), 'a locked run was reported as a check.');
        } finally {
            if ($token !== null) {
                $lock->release('poll_mailboxes', $token);
            }
            foreach ($states as $id => $state) {
                $context->jobStateStore()->save($id, $state);
            }
            [$_GET, $_POST, $_REQUEST] = $old;
            wp_set_current_user($old[3]);
            $wpdb->delete($base . 'mailboxes', ['source_id' => $sourceId]);
            $wpdb->delete($base . 'sources', ['id' => $sourceId]);
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user((int) $admin);
        }
    }

    /** @param array<string, string> $post @return array<string, string> the query of the page a handler redirects to */
    private static function redirectOf(callable $handler, array $post): array
    {
        // The filter throws because the handler exits after redirecting.
        $stop = static fn (string $location) => throw new DomainException('redirect:' . $location);
        add_filter('wp_redirect', $stop, 1);
        [$_GET, $_POST, $_REQUEST] = [[], $post, $post];
        try {
            $handler();
        } catch (DomainException $redirect) {
            if (! str_starts_with($redirect->getMessage(), 'redirect:')) {
                throw $redirect;
            }
            parse_str((string) parse_url(substr($redirect->getMessage(), 9), PHP_URL_QUERY), $query);

            return $query;
        } finally {
            remove_filter('wp_redirect', $stop, 1);
        }
        throw new RuntimeException('The handler did not redirect.');
    }

    /** @param array<string, string> $query */
    private static function htmlOf(callable $render, array $query): string
    {
        [$_GET, $_POST, $_REQUEST] = [$query, [], $query];
        ob_start();
        try {
            $render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
