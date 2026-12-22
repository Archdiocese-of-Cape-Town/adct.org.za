<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish\Events;

use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use DateTimeZone;
use Throwable;

/**
 * Keeps occurrence rows in step with editor saves, REST writes, status changes and deletes.
 * A failed rebuild keeps the old rows and is reported to the editor (notice) or the REST client (500).
 */
final class EventOccurrenceHooks
{
    private const FAILURE_NOTICE = 'The occurrence dates could not be updated. The previous rows were kept; correct the event and retry, or contact an administrator.';

    /** Set while the publisher writes a post itself, so these hooks stand down. */
    private static bool $publishingCandidate = false;

    /** @var array<int, Throwable> */
    private array $restFailures = [];

    private int $restWriteDepth = 0;

    public function __construct(
        private Occurrences $occurrences,
        private ClockInterface $clock,
        private DateTimeZone $timezone
    ) {
    }

    public static function setPublishingCandidate(bool $publishing): void
    {
        self::$publishingCandidate = $publishing;
    }

    public static function isPublishingCandidate(): bool
    {
        return self::$publishingCandidate;
    }

    public function handleSavePost(int $postId, \WP_Post $post, bool $update): void
    {
        if (self::$publishingCandidate || $post->post_type !== EventPostType::POST_TYPE || $post->post_status !== 'publish'
            || wp_is_post_revision($postId) || wp_is_post_autosave($postId)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || (defined('REST_REQUEST') && REST_REQUEST)
            || $this->restWriteDepth > 0) {
            return;
        }
        // An editor form that is present must also be authentic; one that is absent (a status change) still rebuilds.
        $form = $_POST[EventEditor::FORM_KEY] ?? null;
        $nonce = $_POST[EventEditor::NONCE_FIELD] ?? null;
        if (($form !== null || $nonce !== null) && (! is_array($form) || ! is_scalar($nonce)
            || ! current_user_can('edit_post', $postId)
            || ! wp_verify_nonce((string) wp_unslash((string) $nonce), EventEditor::NONCE_ACTION_PREFIX . $postId))) {
            return;
        }
        $this->rebuild($postId, false);
    }

    public function handleRestAfterInsert(\WP_Post $post, \WP_REST_Request $request, bool $creating): void
    {
        if (! self::$publishingCandidate && $post->post_type === EventPostType::POST_TYPE && $post->post_status === 'publish') {
            $this->rebuild((int) $post->ID, true);
        }
    }

    public function handleStatusTransition(string $newStatus, string $oldStatus, \WP_Post $post): void
    {
        if (! self::$publishingCandidate && $post->post_type === EventPostType::POST_TYPE
            && $newStatus !== 'publish' && $newStatus !== $oldStatus) {
            $this->delete((int) $post->ID);
        }
    }

    public function handleBeforeDeletePost(int $postId, \WP_Post $post): void
    {
        if ($post->post_type === EventPostType::POST_TYPE) {
            $this->delete($postId);
        }
    }

    public function beginRestWrite(mixed $response, array $handler, \WP_REST_Request $request): mixed
    {
        if ($this->isEventRestWrite($request)) {
            $this->restWriteDepth++;
        }
        return $response;
    }

    public function endRestWrite(mixed $response, array $handler, \WP_REST_Request $request): mixed
    {
        if ($this->isEventRestWrite($request) && $this->restWriteDepth > 0) {
            $this->restWriteDepth--;
        }
        return $response;
    }

    /** Turn a REST write whose occurrence update failed into a 500 that says what was kept. */
    public function filterRestResponse(mixed $response, \WP_REST_Server $server, \WP_REST_Request $request): mixed
    {
        if (! $this->isEventRestWrite($request)) {
            return $response;
        }
        $postId = absint($request->get_param('id'));
        if ($postId < 1 && $response instanceof \WP_REST_Response) {
            $data = $response->get_data();
            $postId = is_array($data) ? absint($data['id'] ?? 0) : 0;
        }
        if ($postId < 1 || ! isset($this->restFailures[$postId])) {
            return $response;
        }
        unset($this->restFailures[$postId]);
        $message = match (strtoupper($request->get_method())) {
            'POST' => 'The event was saved with ID %1$d, but its occurrence dates could not be refreshed. '
                . 'Update the saved event at ID %1$d instead of retrying the create request; '
                . 'previous occurrence rows were kept. Contact an administrator if the update fails again.',
            'DELETE' => 'Event ID %1$d was deleted, but its occurrence rows could not be removed. '
                . 'Contact an administrator to clean up the orphaned rows.',
            default => 'Event ID %1$d was saved, but its occurrence dates could not be refreshed. '
                . 'Previous occurrence rows were kept. Correct and update event ID %1$d, or contact an administrator.',
        };
        return rest_convert_error_to_response(new \WP_Error(
            'adct_event_occurrence_rebuild_failed',
            sprintf($message, $postId),
            ['status' => 500, 'event_id' => $postId]
        ));
    }

    public function renderFailureNotice(): void
    {
        $screen = get_current_screen();
        $postId = isset($_GET['post']) ? absint($_GET['post']) : 0;
        if (! $screen instanceof \WP_Screen || $screen->post_type !== EventPostType::POST_TYPE
            || $postId < 1 || ! current_user_can('edit_post', $postId)) {
            return;
        }
        $key = $this->failureKey($postId);
        $message = get_transient($key);
        if (is_string($message) && $message !== '') {
            delete_transient($key);
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private function rebuild(int $postId, bool $rest): void
    {
        try {
            $this->occurrences->rebuildEvent($postId, OccurrenceWindow::rollingTwelveMonths($this->clock->now(), $this->timezone));
        } catch (Throwable $failure) {
            $this->recordFailure($postId, $failure, $rest);
        }
    }

    private function delete(int $postId): void
    {
        try {
            $this->occurrences->deleteEventOccurrences($postId);
        } catch (Throwable $failure) {
            $this->recordFailure($postId, $failure, true);
        }
    }

    private function isEventRestWrite(\WP_REST_Request $request): bool
    {
        return in_array(strtoupper($request->get_method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && preg_match('#^/wp/v2/adct_event(?:/\d+)?$#', $request->get_route()) === 1;
    }

    private function recordFailure(int $postId, Throwable $failure, bool $rest): void
    {
        error_log('[ADCT Parish Intake] Event occurrence update failed for event ' . $postId
            . ' (' . get_class($failure) . '): ' . $failure->getMessage());
        if ($rest) {
            $this->restFailures[$postId] = $failure;
        }
        if (is_admin() && current_user_can('edit_post', $postId)) {
            set_transient($this->failureKey($postId), self::FAILURE_NOTICE, 900);
        }
    }

    private function failureKey(int $postId): string
    {
        return 'adct_pi_occurrence_error_' . get_current_user_id() . '_' . $postId;
    }
}
