<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Confirm\ConfirmationOutcome;
use ADCT\ParishIntake\Confirm\ConfirmationResendService;
use ADCT\ParishIntake\Confirm\ResendCooldown;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Publish\SourceMaterialStore;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\SourceAttachment;
use ADCT\ParishIntake\Core\Review\CandidateEditResult;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Infra\Admin\AdminScreen;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\InboundMessageRepository;
use ADCT\ParishIntake\Review\Attachments\AttachmentImageEndpoint;
use ADCT\ParishIntake\Review\Attachments\OcrControl;
use ADCT\ParishIntake\Review\Attachments\PreviewableImage;
use ADCT\ParishIntake\Ops\SubjectAuditPanel;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

/**
 * The wp-admin review queue: tabs, bulk decisions and the single-candidate screen. Every action is its own
 * nonced admin-post route (so Enter in a text field cannot approve, resolve, resend or publish a file), and
 * every route re-resolves the candidate in the caller's scope before reading anything else it posted.
 */
final class ReviewQueuePage extends AdminScreen
{
    public const PAGE_SLUG = 'adct-parish-intake-review';
    private const ACTION = 'adct_pi_review_bulk';
    public const SAVE_ACTION = 'adct_pi_candidate_save';
    public const SAVE_NONCE = 'review_nonce';
    public const RAW_MESSAGE_ACTION = 'adct_pi_candidate_raw_message';
    public const ATTACHMENT_ACTION = 'adct_pi_candidate_attachment';
    /** Opens a blank candidate beside a poster; nothing is published by pressing it. */
    public const CREATE_MANUAL_ACTION = 'adct_pi_candidate_create_manual';
    public const CREATE_MANUAL_NONCE = 'manual_nonce';
    /** #177: clears an ambiguous match in place. */
    public const RESOLVE_MATCH_ACTION = 'adct_pi_candidate_resolve_match';
    public const RESOLVE_MATCH_NONCE = 'resolve_match_nonce';
    /** #176: queues a fresh confirmation preview, against the hourly mail budget. */
    public const RESEND_CONFIRMATION_ACTION = 'adct_pi_candidate_resend_confirmation';
    public const RESEND_CONFIRMATION_NONCE = 'resend_confirmation_nonce';
    /** Both downloads share one nonce: the candidate, not the button, decides which file may be served. */
    public const SOURCE_NONCE = 'source_nonce';
    /** #172: publishing a parish's file is never a mode on a form that approves events. */
    public const PROMOTE_SOURCE_ACTION = 'adct_pi_candidate_promote_source';
    public const PROMOTE_SOURCE_NONCE = 'promote_source_nonce';
    /** #167: shared with the dean's queue, which must post the same name. */
    public const UNPARSED_DATE_FIELD = CandidateReview::UNPARSED_DATE_FIELD;

    /** Serving a stored file is bounded so a large poster cannot exhaust the 90 s limit. */
    private const MAX_DOWNLOAD_BYTES = 10485760;
    private const PAGE_SIZE = 25;
    /** Matches the other screen that enqueues the OCR assets, so a browser holds one copy. */
    private const ASSET_VERSION = '1.0.0';
    private const ACTIONABLE_TABS = ['awaiting_approval', 'unknown_senders', 'low_confidence', 'failed'];
    private const CONFIDENCE_LABELS = [
        'title' => 'Title', 'event_date' => 'Date', 'event_time' => 'Time', 'parish_name' => 'Parish',
        'venue' => 'Venue', 'event_type' => 'Event type', 'contact' => 'Contact', 'description' => 'Description',
        'recurrence' => 'Recurrence',
    ];

    private readonly CandidateReview $review;
    private readonly CandidateDetailView $view;

    /**
     * @param string $pluginFile the plugin's main file, so assets resolve and cache-bust
     * @param ConfirmationResendService|(callable(): ConfirmationResendService)|null $resendConfirmation
     *        the resend service, or a factory so opening the queue does not build the mail stack
     */
    public function __construct(
        private readonly ReviewQueueRepository $queue,
        CandidatePublisher $publisher,
        private readonly ReviewQueuePolicy $policy = new ReviewQueuePolicy(),
        private readonly ?InboundMessageRepository $messages = null,
        private readonly ?AttachmentRepository $attachments = null,
        private readonly ?PrivateStorage $storage = null,
        ?CandidateEditValidator $validator = null,
        private readonly string $pluginFile = '',
        private readonly ?OcrControl $ocr = null,
        private readonly ?AttachmentImageEndpoint $imageEndpoint = null,
        private readonly mixed $resendConfirmation = null,
        private readonly ?SubjectAuditPanel $auditPanel = null,
        private readonly ?SourceMaterialStore $sourceMaterial = null
    ) {
        $this->review = new CandidateReview($queue, $publisher, $policy, $validator ?? new CandidateEditValidator());
        $this->view = new CandidateDetailView();
    }

    /** The detail screen's stylesheet and progressive-enhancement script, on this page only. */
    public function enqueueDetailAssets(string $hookSuffix): void
    {
        if ($this->pluginFile === '' || ! str_contains($hookSuffix, self::PAGE_SLUG)) {
            return;
        }
        $url = plugins_url('assets/candidate-detail.css', $this->pluginFile);
        wp_enqueue_style('adct-parish-intake-candidate-detail', $url, [], '1.1.0');
        wp_enqueue_script(
            'adct-parish-intake-candidate-detail',
            plugins_url('assets/candidate-detail.js', $this->pluginFile),
            [],
            '1.1.0',
            true
        );
    }

    /**
     * The client-side OCR module (ADR 0018), only on a detail screen that could show a poster. A cheap
     * query check, never a database read: this runs on every admin request.
     */
    public function enqueueDetailOcrAssets(string $hookSuffix): void
    {
        if ($this->ocr === null || $this->pluginFile === '' || ! str_contains($hookSuffix, self::PAGE_SLUG)
            || $this->attachments === null || $this->imageEndpoint === null || ! is_admin()) {
            return;
        }
        $screen = get_current_screen();
        if ($screen === null || $screen->base !== self::PAGE_SLUG || absint($this->getText('candidate')) < 1) {
            return;
        }
        $this->ocr->enqueue(self::ASSET_VERSION);
    }

    public function registerMenu(): void
    {
        $reviewer = current_user_can(Capabilities::REVIEW);
        if (! $reviewer && ! current_user_can(Capabilities::APPROVE_DEANERY)) {
            return;
        }
        $badge = $this->queue->counts(get_current_user_id(), wp_get_current_user()->user_email, $reviewer)['awaiting_approval'];
        $label = 'Review queue' . ($badge > 0
            ? ' <span class="awaiting-mod count-' . (int) $badge . '"><span class="pending-count">' . (int) $badge . '</span></span>'
            : '');
        if ($reviewer) {
            add_submenu_page('adct-parish-intake', 'Parish Intake Review queue', $label, Capabilities::REVIEW, self::PAGE_SLUG, [$this, 'renderPage']);
        } else {
            add_menu_page('Parish Intake Review queue', $label, Capabilities::APPROVE_DEANERY, self::PAGE_SLUG, [$this, 'renderPage'], 'dashicons-yes-alt', 58);
        }
    }

    public function renderPage(): void
    {
        [$userId, $email, $reviewer] = CandidateReview::identity('review queue');
        $tab = $this->tab($this->getText('tab'));
        $search = self::search($this->getText('search'));
        $detailId = absint($this->getText('candidate'));
        if ($detailId > 0) {
            $this->renderDetail($this->scopedOr404($detailId, $userId, $email, $reviewer), $tab, $search, $userId, $reviewer);

            return;
        }
        $counts = $this->queue->counts($userId, $email, $reviewer, $search);
        $total = $counts[$tab];
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($this->queryPage(), $pages);
        $rows = $this->queue->find($tab, $userId, $email, $reviewer, $search, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        $actionable = in_array($tab, self::ACTIONABLE_TABS, true);
        ?>
        <div class="wrap">
            <h1>Review queue</h1>
            <p>Awaiting approval shows every scoped approval item, including low-confidence and unknown-sender items. The other pending tabs show each candidate in one primary category. An unknown sender is not verified by assigning a parish.</p>
            <?php $this->renderNotices(); ?>
            <nav class="nav-tab-wrapper" aria-label="Review queue tabs">
                <?php foreach (ReviewQueueRepository::TABS as $key => $label) : ?>
                    <a class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(self::queueUrl($key, $search)); ?>"><?php echo esc_html($label . ' (' . $counts[$key] . ')'); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($tab === 'recent_changes') : ?>
                <p>The change trail lives on each event&rsquo;s own edit screen, in the <strong>Event change history</strong> box (#71). Ordinary approval updates are not listed as instant changes. Deans see the changes to their own deaneries&rsquo; events on the front-end queue (<code>[adct_pi_approval_queue]</code>, issue #72) and can ask for the emailed revert link from there.</p>
            <?php else : ?>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                    <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>" />
                    <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>" />
                    <p class="search-box">
                        <label class="screen-reader-text" for="adct-pi-review-search">Search sender, parish or title</label>
                        <input type="search" id="adct-pi-review-search" name="search" value="<?php echo esc_attr($search); ?>" />
                        <button type="submit" class="button">Search</button>
                    </p>
                </form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>" />
                    <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>" />
                    <input type="hidden" name="search" value="<?php echo esc_attr($search); ?>" />
                    <?php wp_nonce_field(self::ACTION, 'review_nonce'); ?>
                    <?php if ($actionable) : ?>
                        <p>
                            <?php if (array_filter($rows, fn (array $row): bool => $this->review->canApprove($row)) !== []) : ?>
                                <button class="button button-primary" name="bulk_action" value="approve" type="submit">Approve selected</button>
                            <?php endif; ?>
                            <button class="button" name="bulk_action" value="reject" type="submit">Reject selected</button>
                            <label for="adct-pi-reason">Reason for rejection (optional)</label>
                            <input id="adct-pi-reason" type="text" name="reason" maxlength="500" />
                            <?php if ($reviewer) : ?>
                                <label for="adct-pi-assign-parish">Assign parish</label>
                                <select id="adct-pi-assign-parish" name="parish_id">
                                    <option value="">Select an active parish</option>
                                    <?php foreach ($this->queue->activeParishes() as $parish) : ?>
                                        <option value="<?php echo esc_attr((string) $parish['id']); ?>"><?php echo esc_html((string) $parish['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" name="bulk_action" value="assign" type="submit">Assign to selected</button>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <table class="widefat striped">
                        <thead><tr>
                            <th scope="col"><span class="screen-reader-text">Select</span></th>
                            <th scope="col">Event</th><th scope="col">Sender / parish</th>
                            <th scope="col">Status / category</th><th scope="col">Confidence</th>
                            <th scope="col">Updated (UTC)</th><th scope="col">Decision</th>
                        </tr></thead>
                        <tbody>
                            <?php if ($rows === []) : ?>
                                <tr><td colspan="7">No candidates match this view.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($rows as $row) {
                                $this->renderRow($row, $tab, $actionable);
                            } ?>
                        </tbody>
                    </table>
                </form>
                <?php if ($pages > 1) : ?>
                    <p class="tablenav-pages">
                        <?php for ($index = 1; $index <= $pages; $index++) : ?>
                            <a class="button <?php echo $index === $page ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg('paged', $index, self::queueUrl($tab, $search))); ?>"><?php echo esc_html((string) $index); ?></a>
                        <?php endfor; ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    public function handleBulk(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::ACTION, 'review_nonce');
        $action = sanitize_key($this->postText('bulk_action'));
        if (! in_array($action, ['approve', 'reject', 'assign'], true) || ($action === 'assign' && ! $reviewer)) {
            CandidateReview::fail('You cannot perform this review action.', 403);
        }
        if (! in_array($tab, self::ACTIONABLE_TABS, true)) {
            CandidateReview::fail('This view is read-only.', 403);
        }
        $ids = $_POST['candidate_ids'] ?? [];
        $manualIds = $_POST['manual_review_candidate_ids'] ?? [];
        if (! is_array($ids) || ! is_array($manualIds)) {
            CandidateReview::fail('The selected review items are invalid.', 400);
        }
        if ($action === 'approve' && $manualIds !== []) {
            CandidateReview::fail('One or more selected candidates need manual resolution before they can be approved.', 409);
        }
        $parsed = CandidateReview::bulkIds($action === 'approve' ? $ids : array_merge($ids, $manualIds));
        $parishId = absint($this->postText('parish_id'));
        $reason = sanitize_textarea_field($this->postText('reason'));
        if (strlen($reason) > 500 || ($action === 'assign' && $parishId < 1)) {
            CandidateReview::fail('Select an active parish or shorten the rejection reason.', 400);
        }
        if ($action === 'assign') {
            $outcome = ['changed' => 0, 'skipped' => 0, 'manual' => 0];
            foreach ($parsed as $id) {
                try {
                    $outcome['changed'] += (int) $this->queue->assignParish($id, $parishId, $userId, $email);
                } catch (DomainException $failure) {
                    CandidateReview::fail('Candidate #' . $id . ': ' . $failure->getMessage() . ' Earlier items may have been saved.', 409);
                }
            }
        } else {
            $outcome = $this->review->decideMany($parsed, $action, $userId, $email, $reviewer, $reason);
        }
        wp_safe_redirect(add_query_arg($outcome, self::queueUrl($tab, $search)));
        exit;
    }

    /** Save, then approve or reject when asked; a failed validation re-renders the editor with the reviewer's own values. */
    public function handleSave(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::SAVE_ACTION, self::SAVE_NONCE);
        $id = absint($this->postText('candidate_id'));
        $mode = sanitize_key(array_key_exists('save_mode', $_POST) ? $this->postText('save_mode') : 'save');
        if ($id < 1 || ! in_array($mode, ['save', 'approve', 'reject'], true)) {
            CandidateReview::fail('That candidate edit is not valid.', 400);
        }
        $row = $this->scopedOr404($id, $userId, $email, $reviewer);
        if (! CandidateReview::canEdit($row)) {
            CandidateReview::fail('This candidate has already been decided.', 409);
        }
        $outcome = $this->review->save($row, $mode, $userId, $email, $reviewer);
        if ($outcome instanceof CandidateEditResult) {
            // The stored row, not one rebuilt from a half-valid submission: the form shows the typed values.
            $this->renderDetail($row, $tab, $search, $userId, $reviewer, $outcome);

            return;
        }
        $this->back($id, $tab, $search, $outcome);
    }

    /**
     * Opens a blank candidate beside a stored poster. The source candidate decides the message; the
     * attachment must belong to that message, so a crafted POST cannot start from somebody else's poster.
     */
    public function handleCreateManual(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::CREATE_MANUAL_ACTION, self::CREATE_MANUAL_NONCE);
        $candidateId = absint($this->postText('candidate'));
        $attachmentId = absint($this->postText('attachment_id'));
        if ($candidateId < 1) {
            CandidateReview::fail('That candidate is not valid.', 400);
        }
        // Copying from a decided candidate would make a second event nobody approved.
        if (! CandidateReview::canEdit($this->scopedOr404($candidateId, $userId, $email, $reviewer))) {
            CandidateReview::fail('This candidate has already been decided.', 409);
        }
        if ($attachmentId > 0) {
            $this->attachmentOn($attachmentId, $candidateId);
        }
        try {
            $created = $this->queue->createManualCandidate($candidateId, $email, $reviewer, $attachmentId > 0 ? $attachmentId : null);
        } catch (DomainException $failure) {
            CandidateReview::fail($failure->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Manual candidate create failed: ' . $failure->getMessage());
            CandidateReview::fail('The new event could not be started. Try again in a moment.', 500);
        }
        $this->back($created, $tab, $search, ['created' => 1]);
    }

    /**
     * #172: publishes one of the candidate's own files on the event it became. The nonce is checked before
     * any field is read; the candidate decides the event and the message, and the event must name the
     * candidate back. A failure leaves the published event as it was.
     */
    public function handlePromoteSource(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::PROMOTE_SOURCE_ACTION, self::PROMOTE_SOURCE_NONCE);
        $candidateId = absint($this->postText('candidate'));
        $attachmentId = absint($this->postText('attachment_id'));
        $role = $this->postText('role');
        if ($candidateId < 1 || $attachmentId < 1) {
            CandidateReview::fail('That request is not valid.', 400);
        }
        if (! in_array($role, SourceAttachment::ROLES, true)) {
            CandidateReview::fail('That file cannot be published in the role requested.', 400);
        }
        $eventId = (int) ($this->scopedOr404($candidateId, $userId, $email, $reviewer)['match_event_id'] ?? 0);
        if ($eventId < 1) {
            CandidateReview::fail('This candidate has not been published yet.', 409);
        }
        if ((string) get_post_meta($eventId, 'source_candidate_id', true) !== (string) $candidateId) {
            CandidateReview::fail('That event did not come from this candidate.', 409);
        }
        $mimeType = strtolower(trim((string) ($this->attachmentOn($attachmentId, $candidateId)['mime_type'] ?? '')));
        // Unpublishable, not missing: a 404 would tell a dean their bulletin had been deleted.
        if (! SourceAttachment::isPromotableMimeType($mimeType)) {
            CandidateReview::fail(sprintf('A file of type %s cannot be published with an event.', $mimeType), 422);
        }
        if ($this->sourceMaterial === null) {
            CandidateReview::fail('Source material cannot be published on this site.', 409);
        }
        try {
            $this->sourceMaterial->promote($eventId, $attachmentId, $role);
        } catch (DomainException $failure) {
            CandidateReview::fail($failure->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Source material promotion failed: ' . $failure->getMessage());
            CandidateReview::fail('That file could not be published with the event. Try again in a moment.', 500);
        }
        $this->back($candidateId, $tab, $search, ['promoted' => 1]);
    }

    /** Serves the stored original message; the message comes from the candidate, never from the request. */
    public function handleRawMessage(): void
    {
        [$userId, $email, $reviewer] = $this->begin(self::RAW_MESSAGE_ACTION, self::SOURCE_NONCE);
        $candidateId = absint($this->postText('candidate'));
        if ($candidateId < 1 || $this->review->scoped($candidateId, $userId, $email, $reviewer) === null) {
            CandidateReview::fail('This candidate is not in your review queue.', 404);
        }
        $this->sendFile($this->rawMessageFor($candidateId));
    }

    /** Serves one stored attachment, checked against the message of the candidate being viewed. */
    public function handleAttachment(): void
    {
        [$userId, $email, $reviewer] = $this->begin(self::ATTACHMENT_ACTION, self::SOURCE_NONCE);
        $attachmentId = absint($this->postText('attachment_id'));
        $candidateId = absint($this->postText('candidate'));
        if ($attachmentId < 1 || $candidateId < 1) {
            CandidateReview::fail('That attachment is not available.', 404);
        }
        $this->scopedOr404($candidateId, $userId, $email, $reviewer);
        $this->sendFile($this->attachmentFor($attachmentId, $candidateId));
    }

    /**
     * #177: picks the parish (and venue) the event really belongs to, or deliberately leaves it unassigned
     * for the archdiocese. Routed through assignParish(), which checks the new parish against the caller's
     * scope and clears the blocking keys in the same transaction.
     */
    public function handleResolveMatch(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::RESOLVE_MATCH_ACTION, self::RESOLVE_MATCH_NONCE);
        $id = absint($this->postText('candidate_id'));
        if ($id < 1) {
            CandidateReview::fail('That candidate is not valid.', 400);
        }
        if (! CandidateReview::canResolveMatch($this->scopedOr404($id, $userId, $email, $reviewer))) {
            CandidateReview::fail('This candidate has already been decided.', 409);
        }
        // '' is the "leave it unassigned" answer; intOrNull() maps 0, negatives and junk to null.
        $parishId = CandidateFieldSet::intOrNull($this->postText('parish_id')) ?? 0;
        $venueId = CandidateFieldSet::intOrNull($this->postText('venue_id'));
        if ($venueId !== null && $venueId < 1) {
            CandidateReview::fail('That venue is not valid.', 400);
        }
        if ($parishId < 1 && $venueId !== null) {
            CandidateReview::fail('Choose a parish before selecting a venue, or leave the venue blank.', 400);
        }
        try {
            $this->queue->assignParish($id, $parishId, $userId, $email, $reviewer, $venueId, true);
        } catch (DomainException $failure) {
            CandidateReview::fail($failure->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Match resolution failed: ' . $failure->getMessage());
            CandidateReview::fail('The match could not be resolved. Try again in a moment.', 500);
        }
        $this->back($id, $tab, $search, ['resolved' => 1]);
    }

    /**
     * #176: queues a fresh preview. The cooldown is enforced by the booking inside the service's
     * transaction; this only checks the request and reports what happened through the redirect.
     */
    public function handleResendConfirmation(): void
    {
        [$userId, $email, $reviewer, $tab, $search] = $this->begin(self::RESEND_CONFIRMATION_ACTION, self::RESEND_CONFIRMATION_NONCE);
        $id = absint($this->postText('candidate_id'));
        if ($id < 1) {
            CandidateReview::fail('That candidate is not valid.', 400);
        }
        $service = $this->resendService();
        if ($service === null) {
            CandidateReview::fail('Resending a confirmation is not available on this site.', 400);
        }
        $this->scopedOr404($id, $userId, $email, $reviewer);
        try {
            $result = $service->resend($id, $userId, $email, $reviewer);
        } catch (ResendCooldown $failure) {
            $this->back($id, $tab, $search, [
                'resent' => 'cooldown',
                'resent_at' => $failure->lastResentAt->getTimestamp(),
                'resent_next' => $failure->retryAfter->getTimestamp(),
            ]);
        } catch (DomainException $failure) {
            CandidateReview::fail($failure->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Confirmation resend failed: ' . $failure->getMessage());
            $this->back($id, $tab, $search, ['resent' => 'failed']);
        }
        // Rebuilt from the redirect rather than a transient, so it cannot outlive it; re-parsed strictly on the way back.
        $this->back($id, $tab, $search, [
            'resent' => strtolower($result->outcome->name),
            'resent_at' => $result->sentAt->getTimestamp(),
            'resent_next' => $result->nextAllowedAt->getTimestamp(),
            'resent_to' => $result->recipient,
        ]);
    }

    /** The queue URL without the detail parameter, for the "back" link. */
    public static function queueUrl(string $tab, string $search): string
    {
        return add_query_arg(['page' => self::PAGE_SLUG, 'tab' => $tab, 'search' => $search], admin_url('admin.php'));
    }

    /** @param array<string, mixed> $row */
    private function renderRow(array $row, string $tab, bool $actionable): void
    {
        $id = (int) $row['id'];
        $fields = $this->review->fields($row);
        $title = is_string($fields['title'] ?? null) ? $fields['title'] : '(Title unavailable)';
        $decided = ($row['decided_by'] ?? null) ?: ($row['approved_by'] ?? null);
        $canApprove = $this->review->canApprove($row);
        $decidable = $this->policy->canDecide($row);
        $notes = json_decode((string) ($row['notes'] ?? ''), true);
        $warnings = CandidateReview::noteSentences($row, true);
        if (is_array($notes) && in_array(ReviewQueueRepository::MANUAL_NOTE, $notes, true)) {
            // Not a parser problem: a person is typing this event in.
            array_unshift($warnings, 'A person entered this event by hand from the email.');
        }
        $kind = CandidateReview::kindSentence($row);
        if ($kind !== null) {
            array_unshift($warnings, $kind);
        }
        $ai = CandidateReview::aiSentence($row);
        if ($ai !== null) {
            $warnings[] = $ai;
        }
        if (in_array($row['status'] ?? null, ['awaiting_approval', 'duplicate'], true) && ! $canApprove && $decidable) {
            $warnings[] = 'Manual resolution required before approval';
        }
        $uncertain = $this->uncertainFieldCount($fields);
        ?>
        <tr>
            <td><?php if ($actionable && ($decidable || $canApprove)) : ?>
                <input type="checkbox" name="<?php echo esc_attr($canApprove ? 'candidate_ids[]' : 'manual_review_candidate_ids[]'); ?>" value="<?php echo esc_attr((string) $id); ?>"
                    aria-label="<?php echo esc_attr('Select candidate #' . $id . ($canApprove ? '' : ' for rejection or assignment; manual resolution is required before approval')); ?>" />
            <?php endif; ?></td>
            <td><a href="<?php echo esc_url(add_query_arg('candidate', $id, self::queueUrl($tab, ''))); ?>"><?php echo esc_html('#' . $id . ' ' . $title); ?></a></td>
            <td><?php echo esc_html((string) ($row['sender_email'] ?: 'No inbound sender')); ?><br />
                <?php echo esc_html((string) ($row['parish_name'] ?: 'Unassigned parish')); ?></td>
            <td><?php echo esc_html((string) $row['status']); ?><br />
                <span class="description"><?php echo esc_html((string) $row['category']); ?></span>
                <?php foreach ($warnings as $warning) : ?>
                    <br /><strong><?php echo esc_html($warning); ?></strong>
                <?php endforeach; ?>
            </td>
            <td><?php echo esc_html(number_format((float) $row['confidence'] * 100, 0) . '%'); ?>
                <?php if ($uncertain > 0) : ?>
                    <br /><span class="description"><?php echo esc_html($uncertain . ($uncertain === 1 ? ' field needs checking' : ' fields need checking')); ?></span>
                <?php endif; ?></td>
            <td><?php echo esc_html((string) $row['updated_at']); ?></td>
            <td><?php echo esc_html($decided !== null
                ? (string) $decided . ' at ' . (string) ($row['decided_at'] ?? $row['approved_at'] ?? 'unknown time')
                : 'Not decided'); ?></td>
        </tr>
        <?php
    }

    /**
     * The single-candidate screen. A GET only renders, so a prefetched URL cannot change anything.
     *
     * @param array<string, mixed> $row
     */
    private function renderDetail(array $row, string $tab, string $search, int $userId, bool $reviewer, ?CandidateEditResult $attempt = null): void
    {
        $id = (int) $row['id'];
        $messageId = (int) ($row['message_id'] ?? 0);
        $editable = CandidateReview::canEdit($row);
        $unreadable = $this->review->unreadable($row);
        $this->renderNotices();
        $this->view->render(
            $row,
            $messageId > 0 ? $this->messages?->findById($messageId) : null,
            $this->attachmentsOf($id, $messageId),
            $this->queue->activeParishes($userId, $reviewer),
            $tab,
            $search,
            $editable,
            // The form asks for #167's acknowledgement, so an unresolved date does not hide the button.
            $editable && $this->review->canApprove($row, true),
            $attempt,
            $this->isDownloadable(...),
            $this->renderFieldConfidence(...),
            $this->posterPanel($id, $messageId),
            $editable && $messageId > 0,
            // A duplicate can be resolved but not edited (#218); an unreadable row is never offered a resolve.
            ! $unreadable && CandidateReview::canResolveMatch($row) && $this->policy->requiresMatchResolution($row),
            $unreadable,
            $this->resendPanelState($row, $unreadable),
            $this->canPromoteSource($row)
        );
        if ($this->auditPanel !== null) {
            $this->auditPanel->render(AuditSubjectType::EVENT_CANDIDATE, $id, 'Audit trail');
        } else {
            $this->view->renderAuditTrail($this->queue->history($id));
        }
    }

    /** Outcome notices; every value comes from this screen's own redirects and is re-parsed strictly. */
    private function renderNotices(): void
    {
        $notice = static fn (string $class, string $text) => printf('<div class="notice %s inline"><p>%s</p></div>', esc_attr($class), esc_html($text));
        if (isset($_GET['resolved'])) {
            $notice('notice-success', 'The ambiguous match is resolved and recorded in the history below. The event details are '
                . 'still yours to check before you approve it; nothing has been published.');
        } elseif (isset($_GET['created'])) {
            $notice('notice-success', 'A blank event has been created below, beside the poster. Fill in what the poster says, '
                . 'check it against the poster, then choose Approve. Nothing is published until you do.');
        } elseif (isset($_GET['changed'], $_GET['skipped'], $_GET['manual'])) {
            $notice('notice-info', sprintf(
                '%d updated, %d already decided or unchanged, %d require manual resolution before approval.',
                absint($this->getText('changed')),
                absint($this->getText('skipped')),
                absint($this->getText('manual'))
            ));
        }
        if ($this->getText('promoted') === '1') {
            $notice('notice-success', 'The file is now published with the event. It appears on the public event page as its source material.');
        }
        $resend = $this->resendNotice();
        if ($resend !== null) {
            $notice(...$resend);
        }
    }

    /** @return array{string, string}|null the resend outcome's notice class and sentence */
    private function resendNotice(): ?array
    {
        $outcome = $this->getText('resent');
        $format = fn (string $key): ?string => preg_match('/\A-?\d{1,11}\z/D', $this->getText($key)) === 1
            ? (new DateTimeImmutable('@' . (int) $this->getText($key)))->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('d/m/Y H:i')
            : null;
        if ($outcome === 'cooldown') {
            return ['notice-warning', sprintf(
                'The confirmation preview for this event was already resent at %s. You may resend it again after %s.',
                $format('resent_at') ?? 'an earlier time',
                $format('resent_next') ?? 'an hour later'
            )];
        }
        if ($outcome === 'failed') {
            return ['notice-error', 'The confirmation preview could not be sent. Check the mail queue for details; the event itself '
                . 'is unchanged and nothing has been published.'];
        }
        $sent = null;
        foreach (ConfirmationOutcome::cases() as $case) {
            $sent = $case->name === strtoupper($outcome) && $outcome !== '' ? $case : $sent;
        }
        if ($sent === null) {
            return null;
        }
        $recipient = sanitize_email($this->getText('resent_to'));
        $when = $format('resent_at') === null ? '' : ' at ' . $format('resent_at');
        $tail = $format('resent_next') === null ? '' : sprintf(' The next resend may be sent after %s.', $format('resent_next'));

        return match ($sent) {
            ConfirmationOutcome::SUPPRESSED => ['notice-warning', 'Test mode is on, so the confirmation preview was not sent. '
                . 'Nothing was emailed and the event is unchanged.'],
            ConfirmationOutcome::FAILED => ['notice-warning', 'The confirmation preview could not be delivered. Check the mail queue for details.'],
            ConfirmationOutcome::QUEUED => ['notice-success', sprintf('The confirmation preview was queued for %s%s. It goes out with the next mail batch.', $recipient, $when) . $tail],
            default => ['notice-success', sprintf('The confirmation preview was sent to %s%s.', $recipient, $when) . $tail],
        };
    }

    /**
     * The per-field evidence behind the event score, as rows of the summary table; values the parser
     * invented are labelled as guesses.
     *
     * @param array<string, mixed> $fields
     */
    private function renderFieldConfidence(array $fields): void
    {
        $stored = $fields['field_confidence'] ?? null;
        $entries = [];
        foreach (is_array($stored) && is_array($stored['fields'] ?? null) ? $stored['fields'] : [] as $name => $entry) {
            if (is_string($name) && is_array($entry) && isset($entry['score']) && is_numeric($entry['score'])) {
                $origin = is_string($entry['origin'] ?? null) ? $entry['origin'] : 'unknown';
                $flags = array_filter((array) ($entry['flags'] ?? []), 'is_string');
                $entries[] = [
                    self::CONFIDENCE_LABELS[$name] ?? $name,
                    number_format((float) $entry['score'] * 100, 0) . '%',
                    str_replace('_', ' ', $origin),
                    match (true) {
                        $origin === 'unsupported' => 'Not stated in the notice; the parser fell back to a guess.',
                        $flags === [] => '—',
                        default => str_replace('_', ' ', implode(', ', $flags)),
                    },
                ];
            }
        }
        if ($entries === []) {
            return;
        }
        $coverage = isset($stored['coverage']) && is_numeric($stored['coverage']) ? (float) $stored['coverage'] : null;
        ?>
        <tr><th scope="row">Field confidence</th><td>
            <p class="description" style="margin-top:0;">
                Each detail is scored on the evidence behind it. <?php if ($coverage !== null) : ?>
                    The notice supports <?php echo esc_html(number_format($coverage * 100, 0) . '%'); ?> of the fields this event needs.
                <?php endif; ?>
            </p>
            <table class="widefat striped" style="margin:0;">
                <thead><tr><th scope="col">Field</th><th scope="col">Score</th><th scope="col">Evidence</th><th scope="col">Notes</th></tr></thead>
                <tbody>
                <?php foreach ($entries as $cells) : ?>
                    <tr><?php foreach ($cells as $cell) : ?><td><?php echo esc_html($cell); ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </td></tr>
        <?php
    }

    /** @param array<string, mixed> $fields how many scored fields fall below the field threshold */
    private function uncertainFieldCount(array $fields): int
    {
        $stored = $fields['field_confidence'] ?? null;
        if (! is_array($stored) || ! is_array($stored['fields'] ?? null)) {
            return 0;
        }
        $threshold = (float) get_option('adct_parish_intake_field_confidence_threshold', (string) ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD);

        return count(array_filter(
            $stored['fields'],
            static fn (mixed $entry): bool => is_array($entry) && isset($entry['score']) && is_numeric($entry['score']) && (float) $entry['score'] < $threshold
        ));
    }

    /**
     * The first browser-readable poster on the message (or uploaded on My events), previewed beside the form with the OCR control and a
     * full-size link; '' when there is nothing safe to show. Every attachment is still listed below.
     */
    private function posterPanel(int $candidateId, int $messageId): string
    {
        if ($this->attachments === null || $this->ocr === null || $this->imageEndpoint === null) {
            return '';
        }
        try {
            $rows = $messageId > 0
                ? $this->attachments->findStoredImagesForMessage($messageId)
                : $this->attachments->findUploadedForCandidate($candidateId);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Could not look for a poster preview (' . get_class($failure) . ').');

            return '';
        }
        foreach ($rows as $row) {
            $poster = PreviewableImage::fromRow($row);
            if ($poster === null) {
                continue; // not a browser-readable image this plugin stored
            }
            $imageUrl = $this->imageEndpoint->imageUrl($poster->attachmentId);

            return sprintf(
                '<div class="adct-pi-card"><h2>Poster</h2><p class="description">Check the details against the poster before approving. '
                . 'You can also read the words off it in your own browser and correct them here. '
                . '<a href="%1$s" target="_blank" rel="noopener">Open the poster at full size</a> if the words here are too small.%3$s</p>%2$s</div>',
                esc_url($imageUrl),
                $this->ocr->render($imageUrl, 'adct-pi-field-description', __('Read the text on this poster', 'adct-parish-intake')),
                $poster->goesLiveWithItsEvent() ? ' ' . esc_html__('Approving the event also puts this poster on its page.', 'adct-parish-intake') : ''
            );
        }

        return '';
    }

    /**
     * #172: offered only where the POST would be accepted: a store is wired and the candidate's event names
     * the candidate back. Not gated on canEdit(), which is false once the event is published.
     *
     * @param array<string, mixed> $row
     */
    private function canPromoteSource(array $row): bool
    {
        $eventId = (int) ($row['match_event_id'] ?? 0);
        if ($this->sourceMaterial === null || $eventId < 1) {
            return false;
        }
        try {
            $value = get_post_meta($eventId, 'source_candidate_id', true);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Could not read the source candidate for event ' . $eventId . ' (' . get_class($failure) . ').');

            return false;
        }
        $source = absint(is_scalar($value) ? (string) $value : '');

        return $source > 0 && $source === (int) ($row['id'] ?? 0);
    }

    /**
     * #176: what the resend panel needs. Offered for any candidate with saved fields, decided or not; the
     * cooldown is read only to explain the button, on the same clock the service enforces it with.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function resendPanelState(array $row, bool $unreadable): array
    {
        $unavailable = ['available' => false, 'reason' => '', 'lastResentAt' => null, 'nextAllowedAt' => null];
        $service = $this->resendService();
        $fields = $row['fields'] ?? null;
        $hasFields = is_string($fields) ? ! in_array(trim($fields), ['', '{}'], true) : $fields !== null;
        $reason = match (true) {
            $service === null => 'Resending a confirmation is not available on this site.',
            $unreadable => 'These event details cannot be read, so there is nothing to send.',
            ! $hasFields || (int) ($row['message_id'] ?? 0) < 1 => 'This event has no saved details yet, so there is nothing to send. '
                . 'Save the event details first, then resend the confirmation.',
            default => null,
        };
        if ($reason !== null) {
            return ['reason' => $reason] + $unavailable;
        }
        try {
            $last = $service->lastResentAt((int) $row['id']);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Could not read the confirmation resend history (' . get_class($failure) . ').');

            return $unavailable;
        }

        return [
            'available' => true,
            'reason' => '',
            'lastResentAt' => $last,
            'nextAllowedAt' => $last?->modify('+' . ConfirmationResendService::COOLDOWN_SECONDS . ' seconds'),
            'now' => $service->now(),
        ];
    }

    /** The resend service, built on first use; null leaves the panel explaining it is unavailable. */
    private function resendService(): ?ConfirmationResendService
    {
        $service = is_callable($this->resendConfirmation) && ! $this->resendConfirmation instanceof ConfirmationResendService
            ? ($this->resendConfirmation)()
            : $this->resendConfirmation;

        return $service instanceof ConfirmationResendService ? $service : null;
    }

    /** A retention run can remove a file while its row survives; only a file still on disk gets a Download button. */
    private function isDownloadable(string $path): bool
    {
        try {
            return $this->storage !== null && is_file($this->storage->resolveAttachmentPath($path));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The stored raw message for a candidate, or null when it is not available.
     *
     * @return array{path: string, mime_type: string, filename: string}|null
     */
    private function rawMessageFor(int $candidateId): ?array
    {
        $messageId = $this->queue->findMessageOf($candidateId);
        $message = $messageId === null ? null : $this->messages?->findById($messageId);
        $path = self::nonEmpty($message['raw_path'] ?? null);

        return $path === null ? null : ['path' => $path, 'mime_type' => 'message/rfc822', 'filename' => 'message-' . $messageId . '.eml'];
    }

    /** @return list<array<string, mixed>> the email's attachments, or the poster uploaded on My events (ADR 0037) */
    private function attachmentsOf(int $candidateId, int $messageId): array
    {
        if ($this->attachments === null) {
            return [];
        }

        return $messageId > 0 ? $this->attachments->findByMessageId($messageId) : $this->attachments->findUploadedForCandidate($candidateId);
    }

    /** @param array<string, mixed> $attachment on the candidate's own email, or uploaded with this very candidate */
    private function belongsTo(array $attachment, int $candidateId): bool
    {
        $messageId = (int) ($attachment['message_id'] ?? 0);

        return $messageId > 0
            ? $this->queue->findMessageOf($candidateId) === $messageId
            : $candidateId > 0 && (int) ($attachment['candidate_id'] ?? 0) === $candidateId;
    }

    /**
     * The stored file for an attachment, only when it is on the candidate's message.
     *
     * @return array{path: string, mime_type: string, filename: string}|null
     */
    private function attachmentFor(int $attachmentId, int $candidateId): ?array
    {
        $attachment = $attachmentId > 0 ? $this->attachments?->find($attachmentId) : null;
        if ($attachment === null || ! $this->belongsTo($attachment, $candidateId)) {
            return null;
        }
        $path = self::nonEmpty($attachment['storage_path'] ?? null);

        return $path === null ? null : [
            'path' => $path,
            'mime_type' => self::downloadMimeType(self::nonEmpty($attachment['mime_type'] ?? null)),
            'filename' => self::nonEmpty($attachment['filename'] ?? null) ?? 'attachment-' . $attachmentId,
        ];
    }

    /**
     * The attachment row, or a 404 when it is not on the candidate's own message.
     *
     * @return array<string, mixed>
     */
    private function attachmentOn(int $attachmentId, int $candidateId): array
    {
        try {
            $attachment = $attachmentId > 0 ? $this->attachments?->find($attachmentId) : null;
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Could not read attachment ' . $attachmentId . ' (' . get_class($failure) . ').');
            $attachment = null;
        }
        if ($attachment === null || ! $this->belongsTo($attachment, $candidateId)) {
            CandidateReview::fail('That file is not attached to this email.', 404);
        }

        return $attachment;
    }

    /** A MIME type from a parish email becomes a header value, so only a well-formed, expected type passes. */
    private static function downloadMimeType(?string $mimeType): string
    {
        $clean = strtolower(trim((string) $mimeType));

        return preg_match('#^(application|image|audio|video|message)/[a-z0-9.+-]+$#', $clean) === 1
            || in_array($clean, ['text/plain', 'text/csv', 'text/calendar'], true) ? $clean : 'application/octet-stream';
    }

    /**
     * Streams a stored file; the storage adapter resolves only stored names and refuses links.
     *
     * @param array{path: string, mime_type: string, filename: string}|null $file
     */
    private function sendFile(?array $file): never
    {
        try {
            $path = $file === null || $this->storage === null ? null : $this->storage->resolveAttachmentPath($file['path']);
        } catch (Throwable) {
            $path = null;
        }
        if ($path === null) {
            CandidateReview::fail('That file is not available.', 404);
        }
        $size = filesize($path);
        if ($size === false || $size > self::MAX_DOWNLOAD_BYTES) {
            CandidateReview::fail('That file is too large to download here.', 413);
        }
        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            CandidateReview::fail('That file could not be read.', 500);
        }
        // A parish-supplied name is reduced to a harmless token before it becomes a header.
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $file['filename']) ?? 'attachment';
        nocache_headers();
        header('Content-Type: ' . self::downloadMimeType($file['mime_type']));
        header('Content-Length: ' . (string) strlen($contents));
        header("Content-Disposition: attachment; filename=\"{$safeName}\"");
        header('X-Content-Type-Options: nosniff');
        echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary download.
        exit;
    }

    /** @return array{int, string, bool, string, string} the actor, then the posted tab and search */
    private function begin(string $action, string $nonce): array
    {
        $actor = CandidateReview::identity('review queue');
        check_admin_referer($action, $nonce);

        return [...$actor, $this->tab($this->postText('tab')), self::search($this->postText('search'))];
    }

    /** @return array<string, mixed> */
    private function scopedOr404(int $id, int $userId, string $email, bool $reviewer): array
    {
        return $this->review->scoped($id, $userId, $email, $reviewer)
            ?? CandidateReview::fail('This candidate is not in your review queue.', 404);
    }

    /** @param array<string, mixed> $query back to the candidate's own screen, with an outcome */
    private function back(int $id, string $tab, string $search, array $query): never
    {
        wp_safe_redirect(add_query_arg(['candidate' => $id, 'tab' => $tab, 'search' => $search] + $query, self::queueUrl($tab, $search)));
        exit;
    }

    private function tab(string $value): string
    {
        return array_key_exists($value, ReviewQueueRepository::TABS) ? $value : 'awaiting_approval';
    }

    private static function search(string $value): string
    {
        return substr(sanitize_text_field($value), 0, 100);
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
