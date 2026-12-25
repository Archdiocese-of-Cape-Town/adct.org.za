<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Core\Review\CandidateEditResult;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Review\Attachments\PosterImages;
use ADCT\ParishIntake\Review\Attachments\PreviewableImage;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The approval queue as a front-end page for deans (#72; ADR 0008: deans never need wp-admin): the list,
 * approve/reject selected, the shared editor, recent decisions and the changes a dean may ask to revert.
 *
 * Rendering is not authorisation. Every handler re-derives the caller and checks its own nonce, and every
 * write goes through the repository, which re-applies the deanery scope inside its transaction, so a dean
 * moved off a deanery since the page was rendered cannot act on the old page.
 */
final class FrontEndApprovalQueue
{
    public const SHORTCODE = 'adct_approval_queue';
    public const BLOCK = 'adct/approval-queue';
    public const BULK_ACTION = 'adct_pi_front_approve_queue';
    public const SAVE_ACTION = 'adct_pi_front_queue_save';
    public const SAVE_NONCE = 'adct_pi_front_queue_save';
    public const BULK_NONCE = 'adct_pi_front_queue_bulk';
    public const REVERT_ACTION = 'adct_pi_front_queue_revert';
    public const POSTER_ACTION = 'adct_pi_front_queue_poster';

    private const PAGE_SIZE = 25;
    private const QUEUE_NAME = 'approval queue';

    private readonly CandidateReview $review;

    public function __construct(
        private readonly ReviewQueueRepository $queue,
        CandidatePublisher $publisher,
        ReviewQueuePolicy $policy = new ReviewQueuePolicy(),
        ?CandidateEditValidator $validator = null,
        private readonly ?RevertRequest $reverts = null,
        private readonly ?PosterImages $posters = null,
        private readonly ?PrivateStorage $storage = null
    ) {
        $this->review = new CandidateReview($queue, $publisher, $policy, $validator ?? new CandidateEditValidator());
    }

    public function register(): void
    {
        add_shortcode(self::SHORTCODE, [$this, 'render']);
        if (function_exists('register_block_type')) {
            register_block_type(self::BLOCK, [
                'api_version' => 2,
                'title' => __('Parish approval queue', 'adct-parish-intake'),
                'category' => 'widgets',
                'icon' => 'list-view',
                'description' => __('Events waiting for a dean or archdiocese reviewer to decide.', 'adct-parish-intake'),
                'attributes' => ['limit' => ['type' => 'number', 'default' => self::PAGE_SIZE]],
                'render_callback' => fn (array $attributes = []): string => $this->render($attributes),
            ]);
        }
    }

    /** Approve or reject selected items, with the same bounds and refusals as the wp-admin queue. */
    public function handleBulk(): void
    {
        [$userId, $email, $reviewer] = CandidateReview::identity(self::QUEUE_NAME);
        $this->verifyNonce(self::BULK_ACTION, self::BULK_NONCE);
        $action = sanitize_key(CandidateReview::postText('bulk_action'));
        if (! in_array($action, ['approve', 'reject'], true)) {
            CandidateReview::fail('You cannot perform this review action.', 403);
        }
        $ids = CandidateReview::bulkIds($_POST['candidate_ids'] ?? []);
        $reason = substr(sanitize_textarea_field(CandidateReview::postText('reason')), 0, 500);
        $this->redirect($this->review->decideMany($ids, $action, $userId, $email, $reviewer, $reason));
    }

    /** Save a corrected candidate, then decide it when asked; a failed validation re-renders the editor. */
    public function handleSave(): void
    {
        [$userId, $email, $reviewer] = CandidateReview::identity(self::QUEUE_NAME);
        $this->verifyNonce(self::SAVE_ACTION, self::SAVE_NONCE);
        $id = absint(CandidateReview::postText('candidate_id'));
        $mode = sanitize_key(array_key_exists('save_mode', $_POST) ? CandidateReview::postText('save_mode') : 'save');
        if ($id < 1 || ! in_array($mode, ['save', 'approve', 'reject'], true)) {
            CandidateReview::fail('That candidate edit is not valid.', 400);
        }
        $row = $this->review->scoped($id, $userId, $email, $reviewer)
            ?? CandidateReview::fail('This candidate is not in your approval queue.', 404);
        if (! CandidateReview::canEdit($row)) {
            CandidateReview::fail('This candidate has already been decided.', 409);
        }
        $outcome = $this->review->save($row, $mode, $userId, $email, $reviewer);
        if ($outcome instanceof CandidateEditResult) {
            $this->renderCandidateEditor($row, $outcome, $userId, $reviewer);

            return;
        }
        $this->redirect($outcome);
    }

    /**
     * Mails the dean the revert link for one listed change. The revert itself happens over email,
     * because it notifies the parish, so this POST never changes an event. The page says the email is on its
     * way only when it was queued.
     */
    public function handleRevertRequest(): void
    {
        [$userId, $email, $reviewer] = CandidateReview::identity(self::QUEUE_NAME);
        $this->verifyNonce(self::REVERT_ACTION, self::BULK_NONCE);
        $changeId = absint(CandidateReview::postText('change_id'));
        if ($changeId < 1) {
            CandidateReview::fail('That change is not valid.', 400);
        }
        $scoped = $this->queue->findScopedChange($changeId, $userId, $email, $reviewer);
        if ($scoped === null) {
            CandidateReview::fail('That change is not in your approval queue.', 404);
        }
        if ($scoped['reverted_at'] !== null && $scoped['reverted_at'] !== '') {
            CandidateReview::fail('That change has already been reverted.', 409);
        }
        $parishId = (int) ($scoped['parish_id'] ?? 0) ?: null;
        $sent = $this->reverts?->send($changeId, $parishId, $userId, $email) ?? false;
        $this->redirect([$sent ? 'revert_requested' : 'revert_failed' => $changeId]);
    }

    /**
     * Streams the poster of one event in the caller's own queue (ADR 0037). The request names the candidate, never
     * a file, and the deanery scope is applied again here, so a link cannot reach another deanery's poster.
     */
    public function handlePoster(): void
    {
        [$userId, $email, $reviewer] = CandidateReview::identity(self::QUEUE_NAME);
        $raw = $_GET['candidate'] ?? null;
        $id = is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0;
        $nonce = is_string($_GET['_wpnonce'] ?? null) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if ($id < 1 || ! wp_verify_nonce($nonce, self::POSTER_ACTION . '_' . $id)) {
            CandidateReview::fail('That poster link has expired. Please reload the page and try again.', 403);
        }
        $image = $this->review->scoped($id, $userId, $email, $reviewer) === null ? null : ($this->posters?->forCandidate($id)[0] ?? null);
        try {
            $path = $image === null ? null : $this->storage?->resolveAttachmentPath($image->storageName);
        } catch (Throwable) {
            $path = null;
        }
        if ($image === null || $path === null) {
            CandidateReview::fail('That poster is not available.', 404);
        }
        $image->send($path, 'poster');
    }

    private function posterOf(int $candidateId): ?PreviewableImage
    {
        return $this->storage === null ? null : ($this->posters?->forCandidate($candidateId)[0] ?? null);
    }

    /** '' when the event has no poster a browser can show. */
    private function posterUrl(int $candidateId): string
    {
        if ($this->posterOf($candidateId) === null) {
            return '';
        }

        return add_query_arg([
            'action' => self::POSTER_ACTION,
            'candidate' => $candidateId,
            '_wpnonce' => wp_create_nonce(self::POSTER_ACTION . '_' . $candidateId),
        ], admin_url('admin-post.php'));
    }

    /**
     * The shortcode and block output; a suspended or unreadable viewer gets a sentence, never a wp_die()
     * in the middle of a page.
     *
     * @param array<string, mixed> $attributes
     */
    public function render(array $attributes = []): string
    {
        if (! $this->canView()) {
            return self::box(esc_html__('Please sign in with the link emailed to you to see your approval queue.', 'adct-parish-intake'));
        }
        if (! CandidateReview::isActive(wp_get_current_user())) {
            return self::box(esc_html__('Your approval queue is unavailable right now.', 'adct-parish-intake'));
        }
        [$userId, $email, $reviewer] = CandidateReview::identity(self::QUEUE_NAME);
        $limit = is_numeric($attributes['limit'] ?? null) ? max(1, min(50, (int) $attributes['limit'])) : self::PAGE_SIZE;
        try {
            $awaiting = $this->queue->find('awaiting_approval', $userId, $email, $reviewer, '', $limit, 0);
            $decided = $this->queue->find('recently_decided', $userId, $email, $reviewer, '', 10, 0);
            $changes = $this->queue->recentChanges($userId, $email, $reviewer, 10);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Approval queue render failed: ' . $failure->getMessage());

            return self::box(esc_html__('Your approval queue could not be loaded. Please try again shortly.', 'adct-parish-intake'));
        }
        $editId = absint(is_string($_GET['adct_pi_edit'] ?? null) ? wp_unslash($_GET['adct_pi_edit']) : '0');
        if ($editId > 0) {
            // One candidate, one decision: the editor replaces the list. The POST re-checks the same scope.
            $candidate = $this->review->scoped($editId, $userId, $email, $reviewer);
            if ($candidate === null) {
                return self::box(esc_html__('That candidate is not in your approval queue.', 'adct-parish-intake'));
            }
            ob_start();
            try {
                $this->renderCandidateEditor($candidate, null, $userId, $reviewer);
            } catch (Throwable) {
                ob_end_clean();

                return self::box(esc_html__('That candidate could not be opened. Please try again shortly.', 'adct-parish-intake'));
            }

            return $this->renderNotice() . (string) ob_get_clean();
        }

        return '<div class="adct-approval-queue">' . $this->renderNotice()
            . '<h2>' . esc_html__('Events waiting for approval', 'adct-parish-intake') . '</h2>'
            . $this->renderAwaiting($awaiting) . $this->renderDecided($decided) . $this->renderChanges($changes) . '</div>';
    }

    /** An archdiocese reviewer or a deanery approver; anyone else gets the sign-in prompt. */
    public function canView(): bool
    {
        return is_user_logged_in() && (current_user_can(Capabilities::REVIEW) || current_user_can(Capabilities::APPROVE_DEANERY));
    }

    /** @param list<array<string, mixed>> $rows */
    private function renderAwaiting(array $rows): string
    {
        if ($rows === []) {
            return '<p class="adct-queue-empty">' . esc_html__('Nothing is waiting for you. Thank you.', 'adct-parish-intake') . '</p>';
        }
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::BULK_ACTION) . '" />'
            . wp_nonce_field(self::BULK_ACTION, self::BULK_NONCE, false)
            . self::tableHead(['<span class="screen-reader-text">' . esc_html__('Select', 'adct-parish-intake') . '</span>',
                esc_html__('Event', 'adct-parish-intake'), esc_html__('Parish and sender', 'adct-parish-intake'),
                esc_html__('Status', 'adct-parish-intake'), esc_html__('When', 'adct-parish-intake')]);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $canApprove = $this->review->canApprove($row);
            $decidable = $this->review->policy->canDecide($row);
            $editable = CandidateReview::canEdit($row);
            $html .= '<tr><td>' . ($canApprove || $decidable
                ? '<input type="checkbox" name="candidate_ids[]" value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(
                    $canApprove ? 'Select candidate #%d' : 'Select candidate #%d for rejection; manual resolution is required before approval',
                    $id
                )) . '" />'
                : '') . '</td>'
                . '<td><strong>#' . esc_html((string) $id) . ' ' . esc_html($this->review->title($row)) . '</strong>'
                . (($kind = CandidateReview::kindSentence($row)) !== null ? '<br /><span class="description">' . esc_html($kind) . '</span>' : '')
                . (($ai = CandidateReview::aiSentence($row)) !== null ? '<br /><strong class="adct-pi-ai-filled">' . esc_html($ai) . '</strong>' : '')
                . ($editable ? '<br /><a href="' . esc_url(add_query_arg(['adct_pi_edit' => $id], $this->currentUrl())) . '">'
                    . esc_html__('Edit before deciding', 'adct-parish-intake') . '</a>' : '')
                . (($poster = $this->posterUrl($id)) !== '' ? '<br /><a href="' . esc_url($poster) . '" target="_blank" rel="noopener">'
                    . esc_html__('View the poster', 'adct-parish-intake') . '</a>' : '') . '</td>'
                . '<td>' . esc_html((string) ($row['parish_name'] ?: __('Unassigned parish', 'adct-parish-intake')))
                . '<br /><span class="description">' . esc_html((string) ($row['sender_email'] ?: __('No inbound sender', 'adct-parish-intake'))) . '</span></td>'
                . '<td>' . esc_html(self::statusLabel((string) $row['status']))
                . ' <span class="description">' . esc_html(number_format((float) $row['confidence'] * 100, 0) . '%') . '</span>'
                . (! $canApprove && $decidable ? '<br /><strong>' . esc_html__('Manual resolution required before approval', 'adct-parish-intake') . '</strong>' : '');
            // #167: say a date was found and not understood, and point at the editor, which asks.
            foreach (CandidateReview::noteSentences($row) as $sentence) {
                $html .= '<br /><span class="description">' . esc_html($sentence) . '</span>';
            }
            if ($editable && $this->review->policy->hasUnparsedDateTime($row)) {
                $html .= '<br /><span class="description">'
                    . esc_html__('Open the candidate to correct it, or to confirm you have read this and approve it anyway.', 'adct-parish-intake') . '</span>';
            }
            $html .= '</td><td>' . esc_html(self::formatWhen((string) ($row['updated_at'] ?? ''))) . '</td></tr>';
        }

        return $html . '</tbody></table><p class="adct-queue-actions">'
            . '<button type="submit" name="bulk_action" value="approve" class="wp-button button button-primary">' . esc_html__('Approve selected', 'adct-parish-intake') . '</button> '
            . '<button type="submit" name="bulk_action" value="reject" class="wp-button button">' . esc_html__('Reject selected', 'adct-parish-intake') . '</button></p>'
            . '<p><label for="adct_pi_reason">' . esc_html__('Reason (only needed when rejecting)', 'adct-parish-intake')
            . '</label><br /><textarea id="adct_pi_reason" name="reason" rows="2" maxlength="500"></textarea></p></form>';
    }

    /** @param list<array<string, mixed>> $rows */
    private function renderDecided(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '<h2>' . esc_html__('Recent decisions', 'adct-parish-intake') . '</h2>'
            . self::tableHead([esc_html__('Event', 'adct-parish-intake'), esc_html__('Parish', 'adct-parish-intake'), esc_html__('Decided', 'adct-parish-intake')]);
        foreach ($rows as $row) {
            $who = (string) ((($row['decided_by'] ?? '') ?: ($row['approved_by'] ?? '')) ?? '');
            /* translators: %s: date and time the decision was recorded. */
            $html .= '<tr><td>#' . esc_html((string) $row['id']) . ' ' . esc_html($this->review->title($row)) . '</td>'
                . '<td>' . esc_html((string) ($row['parish_name'] ?: '')) . '</td>'
                . '<td>' . esc_html(sprintf(__('Rejected on %s', 'adct-parish-intake'), self::formatWhen((string) ($row['decided_at'] ?? ''))))
                /* translators: %s: email address of the person who decided. */
                . ($who !== '' ? ' ' . esc_html(sprintf(__('by %s', 'adct-parish-intake'), $who)) : '') . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /** @param list<array<string, mixed>> $rows */
    private function renderChanges(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '<h2>' . esc_html__('Recent changes', 'adct-parish-intake') . '</h2>'
            . self::tableHead([esc_html__('Change', 'adct-parish-intake'), esc_html__('Parish', 'adct-parish-intake'),
                esc_html__('When', 'adct-parish-intake'), esc_html__('Revert', 'adct-parish-intake')]);
        foreach ($rows as $row) {
            $kind = match ((string) $row['kind']) {
                'update' => __('Update', 'adct-parish-intake'),
                'cancel' => __('Cancellation', 'adct-parish-intake'),
                'postpone' => __('Postponement', 'adct-parish-intake'),
                'revert' => __('Revert', 'adct-parish-intake'),
                default => (string) $row['kind'],
            };
            $html .= '<tr><td>' . esc_html(sprintf('%s of event #%d by %s', $kind, (int) $row['event_id'], (string) $row['actor'])) . '</td>'
                . '<td>' . esc_html((string) ($row['parish_name'] ?: '')) . '</td>'
                . '<td>' . esc_html(self::formatWhen((string) $row['created_at'])) . '</td><td>';
            if (($row['reverted_at'] ?? null) !== null && (string) $row['reverted_at'] !== '') {
                /* translators: %s: email address of whoever reverted the change. */
                $html .= '<span class="description">' . esc_html(sprintf(__('Reverted by %s', 'adct-parish-intake'), (string) $row['reverted_by'])) . '</span>';
            } else {
                // Reverting notifies the parish, so it happens over an emailed link.
                $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                    . '<input type="hidden" name="action" value="' . esc_attr(self::REVERT_ACTION) . '" />'
                    . '<input type="hidden" name="change_id" value="' . esc_attr((string) (int) $row['id']) . '" />'
                    . wp_nonce_field(self::REVERT_ACTION, self::BULK_NONCE, false)
                    . '<button type="submit" class="wp-button button">' . esc_html__('Ask to revert', 'adct-parish-intake') . '</button></form>';
            }
            $html .= '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /**
     * The shared candidate form, limited to the parishes in the dean's deaneries; a rejected save shows
     * the values the dean typed rather than snapping back to the stored row.
     *
     * @param array<string, mixed> $row
     */
    private function renderCandidateEditor(array $row, ?CandidateEditResult $attempt, int $userId, bool $reviewer): void
    {
        $id = (int) $row['id'];
        $inputs = $attempt?->submittedInputs() ?: CandidateFieldSet::fromFields(
            $this->review->fields($row),
            CandidateFieldSet::decodeFields($row['recurrence'] ?? null)
        )->toInputs();
        echo '<div class="adct-approval-queue"><h2>' . esc_html(sprintf('Edit candidate #%d', $id)) . '</h2>';
        // #167: every unread value is named; only the date is asked about, inside the form.
        $unreadTimes = array_diff(CandidateReview::noteSentences($row), [CandidateReview::unparsedDateSentence($row)]);
        foreach ($unreadTimes as $sentence) {
            echo '<div class="notice notice-warning"><p>' . esc_html($sentence) . '</p></div>';
        }
        if (($poster = $this->posterUrl($id)) !== '') {
            echo '<p><a href="' . esc_url($poster) . '" target="_blank" rel="noopener"><img src="' . esc_url($poster) . '" alt="'
                . esc_attr__('The poster sent with this event', 'adct-parish-intake') . '" style="max-width:100%;max-height:28rem;height:auto;width:auto;" /></a><br />'
                . esc_html__('Check the details against the poster. Select it to see it at full size.', 'adct-parish-intake')
                . ($this->posterOf($id)?->goesLiveWithItsEvent() === true
                    ? ' ' . esc_html__('Approving the event also puts this poster on its page.', 'adct-parish-intake') : '') . '</p>';
        }
        (new CandidateEditForm())->render(
            $inputs,
            $attempt?->errors ?? [],
            $this->queue->activeParishes($userId, $reviewer),
            ['action' => self::SAVE_ACTION, 'candidate_id' => $id, CandidateEditForm::RETURN_FIELD => $this->currentUrl()],
            self::SAVE_ACTION,
            self::SAVE_NONCE,
            CandidateReview::canEdit($row),
            $this->review->canApprove($row, true),
            CandidateReview::unparsedDateSentence($row),
            __('Save and reject', 'adct-parish-intake'),
            null,
            AiFilledFields::of($this->review->fields($row))
        );
        echo '<p><a href="' . esc_url($this->currentUrl()) . '">' . esc_html__('Back to your queue', 'adct-parish-intake') . '</a></p></div>';
    }

    /** Front-end forms post to admin-post.php without check_admin_referer(), so the nonce is verified here. */
    private function verifyNonce(string $action, string $field): void
    {
        $nonce = sanitize_text_field(CandidateReview::postText($field));
        if ($nonce === '' || ! wp_verify_nonce($nonce, $action)) {
            CandidateReview::fail('That approval request has expired. Please reload the page and try again.', 403);
        }
    }

    /** @param array<string, string|int> $query */
    private function redirect(array $query): never
    {
        wp_safe_redirect(add_query_arg($query, $this->currentUrl()));
        exit;
    }

    /** The page the queue was rendered on, without this queue's own outcome arguments. */
    private function currentUrl(): string
    {
        $own = ['adct_pi_edit', 'changed', 'skipped', 'manual', 'saved', 'decision', 'revert_requested', 'revert_failed'];
        // Shown: its own address, whatever page led here. Posted: the page it was sent from (see ParishPortal::url()).
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
            return remove_query_arg($own);
        }
        $carried = CandidateReview::postText(CandidateEditForm::RETURN_FIELD);
        $referer = CandidateEditForm::isLocalPath($carried) ? $carried : wp_get_referer();

        return is_string($referer) && $referer !== '' ? remove_query_arg($own, $referer) : home_url('/');
    }

    private function renderNotice(): string
    {
        $notices = [];
        if (isset($_GET['changed'], $_GET['skipped'], $_GET['manual'])) {
            $notices[] = sprintf(
                /* translators: 1: number updated, 2: number already decided, 3: number needing manual resolution. */
                __('%1$d updated, %2$d already decided or unchanged, %3$d require manual resolution before approval.', 'adct-parish-intake'),
                ...array_map(static fn (string $key): int => absint(is_string($_GET[$key]) ? wp_unslash($_GET[$key]) : ''), ['changed', 'skipped', 'manual'])
            );
        }
        if (isset($_GET['revert_requested'])) {
            $notices[] = __('We have emailed you a confirmation link. Open it to revert that change.', 'adct-parish-intake');
        }
        if (isset($_GET['revert_failed'])) {
            $notices[] = __('The confirmation email could not be sent, so nothing was changed. Please try again shortly.', 'adct-parish-intake');
        }
        if (isset($_GET['saved'])) {
            $notices[] = __('Your changes were saved.', 'adct-parish-intake');
        }

        return implode('', array_map(static fn (string $text): string => '<div class="notice notice-info"><p>' . esc_html($text) . '</p></div>', $notices));
    }

    private static function box(string $escaped): string
    {
        return '<div class="adct-approval-queue"><p>' . $escaped . '</p></div>';
    }

    /** @param list<string> $escapedHeadings */
    private static function tableHead(array $escapedHeadings): string
    {
        return '<table class="widefat striped adct-queue-table"><thead><tr><th scope="col">'
            . implode('</th><th scope="col">', $escapedHeadings) . '</th></tr></thead><tbody>';
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'awaiting_approval' => __('Awaiting approval', 'adct-parish-intake'),
            'approved' => __('Approved', 'adct-parish-intake'),
            'published' => __('Published', 'adct-parish-intake'),
            'rejected' => __('Rejected', 'adct-parish-intake'),
            default => $status,
        };
    }

    /** The stored UTC timestamp, in the archdiocese's timezone. */
    private static function formatWhen(string $utc): string
    {
        try {
            return trim($utc) === '' ? __('Unknown time', 'adct-parish-intake')
                : (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('d/m/Y H:i');
        } catch (\Exception) {
            return __('Unknown time', 'adct-parish-intake');
        }
    }
}
