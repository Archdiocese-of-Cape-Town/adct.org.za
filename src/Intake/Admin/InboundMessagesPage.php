<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Admin;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
use ADCT\ParishIntake\Intake\InboundMessageProcessingJob;
use ADCT\ParishIntake\Intake\InboundMessageRecord;
use ADCT\ParishIntake\Intake\InboundMessageRepository;
use ADCT\ParishIntake\Intake\InboundMessageStore;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** The Inbox: stored messages with their processing status, and reprocessing of failed ones. */
final class InboundMessagesPage extends AdminScreen
{
    protected const PAGE_SLUG = 'adct-parish-intake-inbox';
    protected const CAPABILITY = Capabilities::REVIEW;
    protected const DENIED = 'You do not have permission to access the inbox.';
    private const ACTION = 'adct_pi_reprocess_inbound_messages';
    private const NONCE_FIELD = 'adct_pi_reprocess_nonce';
    private const PAGE_SIZE = 25;
    private const STATUS_LABELS = [
        InboundMessageRecord::STATUS_RECEIVED => 'Received',
        InboundMessageRecord::STATUS_EXTRACTING => 'Extracting',
        InboundMessageRecord::STATUS_PARSED => 'Parsed',
        InboundMessageRecord::STATUS_FAILED => 'Failed',
        InboundMessageRecord::STATUS_IGNORED => 'Ignored',
    ];

    public function __construct(
        private InboundMessageRepository $inboundMessages,
        private InboundMessageStore $messageStore,
        private InboundMessageProcessingJob $processingJob,
        private JobRunner $jobRunner,
        private ClockInterface $clock
    ) {
    }

    public function registerMenu(): void
    {
        add_submenu_page('adct-parish-intake', 'Parish Intake Inbox', 'Inbox', Capabilities::REVIEW, self::PAGE_SLUG, [$this, 'renderPage']);
    }

    public function handleReprocess(): void
    {
        $this->requireCapability();
        check_admin_referer(self::ACTION, self::NONCE_FIELD);
        $requeued = $this->messageStore->requeueFailedMessages($this->postedMessageIds(), self::utcTimestamp($this->clock));
        $runStatus = null;
        if ($requeued !== []) {
            try {
                $this->processingJob->prioritizeMessageIds($requeued);
                $runStatus = $this->jobRunner->run($this->processingJob, true)->status;
            } catch (Throwable $failure) {
                error_log('[ADCT Parish Intake] Inbound message reprocessing could not complete (' . get_class($failure) . ').');
                $runStatus = JobRunStatus::FAILED;
            } finally {
                $this->processingJob->clearPrioritizedMessageIds();
            }
        }
        $status = self::status($this->postText('inbox_status'));
        $this->redirect(['requeued' => count($requeued), 'run_status' => $runStatus?->value ?? 'none'] + ($status === null ? [] : ['status' => $status]));
    }

    public function renderPage(): void
    {
        $this->requireCapability();
        $requested = sanitize_key($this->getText('status'));
        $status = self::status($requested);
        $total = $this->inboundMessages->countForInbox($status);
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($this->queryPage(), $totalPages);
        $messages = $this->inboundMessages->findForInbox($status, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        $reprocessButton = '<button class="button button-primary" type="submit" name="reprocess_bulk" value="1">Reprocess selected failed messages</button>';
        ?>
        <div class="wrap">
            <h1>Inbox</h1>
            <p>Messages are stored privately and processed in bounded jobs. This screen shows message details and processing notes, not the email body or attachments.</p>
            <p>Reprocessing uses the same protected email file and message record. It does not poll the mailbox, change its checkpoint, publish an event, or send confirmation email.</p>
            <?php $this->renderResultNotice(); ?>
            <?php if ($requested !== '' && $status === null) : ?>
                <div class="notice notice-warning"><p>The selected status filter was not recognized; showing all messages.</p></div>
            <?php endif; ?>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>" />
                <label for="adct-pi-inbox-status">Filter by status</label>
                <select id="adct-pi-inbox-status" name="status">
                    <option value="" <?php selected($status ?? '', ''); ?>>All messages</option>
                    <?php foreach (self::STATUS_LABELS as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($status, $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php submit_button('Filter', 'secondary', '', false); ?>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>" />
                <input type="hidden" name="inbox_status" value="<?php echo esc_attr($status ?? ''); ?>" />
                <?php wp_nonce_field(self::ACTION, self::NONCE_FIELD); ?>
                <p><?php echo $reprocessButton; ?> <span class="description">Select up to <?php echo esc_html((string) InboundMessageProcessingJob::MAX_REPROCESS_BATCH); ?> failed messages.</span></p>
                <table class="widefat striped">
                    <thead><tr><th scope="col"><span class="screen-reader-text">Select</span></th><th scope="col">Received</th><th scope="col">Sender</th><th scope="col">Subject</th><th scope="col">Status</th><th scope="col">Error or note</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        <?php if ($messages === []) : ?>
                            <tr><td colspan="7">No messages match this filter.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($messages as $message) {
                            $this->renderMessageRow($message);
                        } ?>
                    </tbody>
                </table>
                <p><?php echo $reprocessButton; ?></p>
            </form>
            <?php $this->renderPrevNext($status === null ? [] : ['status' => $status], $page, $totalPages, sprintf('%d messages', $total)); ?>
        </div>
        <?php
    }

    /** @param array<string, mixed> $message */
    private function renderMessageRow(array $message): void
    {
        $id = (int) ($message['id'] ?? 0);
        $text = static fn (string $key): string => is_string($message[$key] ?? null) ? $message[$key] : '';
        $status = $text('status');
        $canReprocess = $status === InboundMessageRecord::STATUS_FAILED && $id > 0;
        ?>
        <tr>
            <td><input type="checkbox" name="message_ids[]" value="<?php echo esc_attr((string) $id); ?>" aria-label="<?php echo esc_attr(sprintf('Select message %d for reprocessing', $id)); ?>" <?php disabled(! $canReprocess); ?> /></td>
            <td><?php echo esc_html(self::receivedAt($message['received_at'] ?? null)); ?></td>
            <td>
                <?php if ($text('sender_name') !== '') : ?>
                    <strong><?php echo esc_html($text('sender_name')); ?></strong><br />
                <?php endif; ?>
                <?php echo esc_html($text('sender_email') !== '' ? $text('sender_email') : 'Unknown sender'); ?>
                <?php if (in_array($message['is_auto_reply'] ?? null, [1, '1', true], true)) : ?>
                    <br /><span class="description">Automated or mailing-list message</span>
                <?php endif; ?>
            </td>
            <td><strong>#<?php echo esc_html((string) $id); ?></strong><br /><?php echo esc_html($text('subject') !== '' ? $text('subject') : '(No subject)'); ?></td>
            <td><?php echo esc_html($status === InboundMessageRecord::STATUS_SKIPPED ? 'Ignored' : (self::STATUS_LABELS[$status] ?? 'Unknown')); ?></td>
            <td><?php echo esc_html($text('error') !== '' ? $text('error') : '—'); ?></td>
            <td>
                <?php if ($canReprocess) : ?>
                    <button class="button button-secondary" type="submit" name="reprocess_one" value="<?php echo esc_attr((string) $id); ?>">Reprocess</button>
                <?php else : ?>
                    <span aria-hidden="true">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private function renderResultNotice(): void
    {
        if (! is_string($_GET['requeued'] ?? null) || ! is_string($_GET['run_status'] ?? null)) {
            return;
        }
        $requeued = absint($this->getText('requeued'));
        [$class, $format] = $requeued === 0
            ? ['notice-info', 'No failed messages were selected for reprocessing.']
            : match (JobRunStatus::tryFrom(sanitize_key($this->getText('run_status')))) {
                JobRunStatus::COMPLETED => ['notice-info', 'The reprocess attempt finished for %d message(s). Review each status and note below; messages that still failed need attention.'],
                JobRunStatus::LOCKED => ['notice-warning', '%d failed message(s) were requeued. Another processing run is active and will pick them up.'],
                JobRunStatus::TIME_BUDGET_REACHED, JobRunStatus::ITEM_BUDGET_REACHED => ['notice-warning', '%d failed message(s) were requeued. Processing paused at its safety limit; remaining messages will be picked up by the next scheduled run.'],
                default => ['notice-error', '%d failed message(s) were requeued, but processing did not finish. Check Scheduled jobs; the messages remain available for another run.'],
            };
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html(sprintf($format, $requeued)) . '</p></div>';
    }

    private static function status(string $value): ?string
    {
        $status = sanitize_key($value);

        return in_array($status, InboundMessageRecord::FILTER_STATUSES, true) ? $status : null;
    }

    /** @return list<int> */
    private function postedMessageIds(): array
    {
        if (isset($_POST['reprocess_one'])) {
            $submitted = [wp_unslash($_POST['reprocess_one'])];
        } elseif (isset($_POST['reprocess_bulk'])) {
            $submitted = is_array($_POST['message_ids'] ?? null) ? wp_unslash($_POST['message_ids']) : [];
        } else {
            wp_die(esc_html__('Choose one failed message or select failed messages to reprocess.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        if (count($submitted) > InboundMessageProcessingJob::MAX_REPROCESS_BATCH) {
            wp_die(esc_html__('Select no more than 20 failed messages at a time.', 'adct-parish-intake'), '', ['response' => 400]);
        }
        $ids = [];
        foreach ($submitted as $value) {
            $id = (is_string($value) || is_int($value)) && preg_match('/\A[1-9]\d{0,18}\z/', (string) $value) === 1
                ? filter_var((string) $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if (! is_int($id)) {
                wp_die(esc_html__('A selected message ID is invalid.', 'adct-parish-intake'), '', ['response' => 400]);
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /** A stored UTC `Y-m-d H:i:s` in the site's time zone; anything else is shown as stored. */
    private static function receivedAt(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return 'Unknown date';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            return $value;
        }

        return $date->setTimezone(function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('Africa/Johannesburg'))->format('Y-m-d H:i T');
    }
}
