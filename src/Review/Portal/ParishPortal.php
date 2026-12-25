<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Portal;

use ADCT\ParishIntake\Core\Directory\SenderLookup;
use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Review\CandidateEditResult;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimiter;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use ADCT\ParishIntake\Review\CandidateEditForm;
use ADCT\ParishIntake\Review\CandidateReview;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

/**
 * My events (E9, ADR 0028): a signed-in parish contact lists, edits, cancels and duplicates their parishes'
 * events and submits new ones. Every submission becomes an `awaiting_approval` candidate (source `portal`).
 * A new event waits for a dean or reviewer (ADR 0008); a change or cancellation is published at once when the
 * injected publication authority allows it (ADR 0023, 0036). Every handler re-derives the contact and
 * their parishes from the directory and checks its nonce; posted IDs are only ever looked up inside them.
 */
final class ParishPortal
{
    public const SHORTCODE = 'adct_my_events';
    public const BLOCK = 'adct/my-events';
    public const SUBMIT_ACTION = 'adct_pi_portal_submit';
    public const CANCEL_ACTION = 'adct_pi_portal_cancel';
    public const NONCE = 'adct_pi_portal_nonce';
    public const VIEW = 'adct_pi_portal';

    public function __construct(
        private readonly PortalRepository $portal,
        private readonly CandidateEditValidator $validator,
        private readonly ActionTokenRateLimiter $limiter,
        private readonly CandidatePublisher $publisher,
        private readonly PublicationAuthorityInterface $authority,
        private readonly ParishContactRepository $contacts,
        private readonly MagicLinkLoginRequestPage $login,
        private readonly ?PosterUpload $posters = null,
        private readonly ?ClockInterface $clock = null
    ) {
    }

    public function register(): void
    {
        add_shortcode(self::SHORTCODE, [$this, 'render']);
        if (function_exists('register_block_type')) {
            register_block_type(self::BLOCK, [
                'api_version' => 2,
                'title' => __('My parish events', 'adct-parish-intake'),
                'category' => 'widgets',
                'icon' => 'calendar-alt',
                'description' => __('Where a signed-in parish contact manages their parish events.', 'adct-parish-intake'),
                'attributes' => [],
                'render_callback' => fn (): string => $this->render(),
            ]);
        }
    }

    /** The shortcode and block output: the sign-in form, the list, or one form named in the query string. */
    public function render(): string
    {
        if (! is_user_logged_in()) {
            return self::box(esc_html__('Sign in to see and change your parish events.', 'adct-parish-intake')) . $this->login->render();
        }
        $contact = $this->contact();
        if (is_string($contact)) {
            return self::box(esc_html($contact));
        }
        [$user, $parishes] = $contact;
        try {
            $view = sanitize_key(self::query(self::VIEW));
            $eventId = absint(self::query('event'));
            if (in_array($view, ['edit', 'duplicate', 'cancel'], true)) {
                $event = $this->portal->event($eventId, array_keys($parishes));
                if ($event === null) {
                    return self::box(esc_html__('That event is not one of your parish events.', 'adct-parish-intake'));
                }
                if ($view === 'cancel') {
                    return $this->cancelForm($event);
                }

                return $this->form(
                    CandidateFieldSet::fromFields($event['fields'], $event['recurrence'])->toInputs(),
                    [],
                    $parishes,
                    $view === 'edit' ? $eventId : null
                );
            }
            if ($view === 'new') {
                return $this->form(['parish_id' => array_key_first($parishes)], [], $parishes, null);
            }

            return $this->listing($parishes);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] My events failed for user ' . (int) $user->ID . ': ' . $failure->getMessage());

            return self::box(esc_html__('Your events could not be loaded. Please try again shortly.', 'adct-parish-intake'));
        }
    }

    /** A new event (waits for approval) or, with event_id, a change to a published event (live at once for a verified contact, ADR 0036). */
    public function handleSubmit(): void
    {
        [$user, $parishes] = $this->requireContact();
        // PHP drops every field, the nonce included, when the request is over post_max_size.
        if ($this->posters !== null && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            CandidateReview::fail($this->posters->tooLarge(), 413);
        }
        $this->verifyNonce(self::SUBMIT_ACTION);
        $eventId = absint(CandidateReview::postText('event_id'));
        $event = null;
        if ($eventId > 0) {
            $event = $this->portal->event($eventId, array_keys($parishes))
                ?? CandidateReview::fail('That event is not one of your parish events.', 404);
        }
        $stored = $event['fields'] ?? [];
        $form = CandidateReview::readEditForm($_POST);
        // A contact cannot feature an event or change its status here; cancelling is its own request.
        $form['featured'] = ! empty($stored['featured']) ? '1' : '';
        unset($form['status_flag']);
        $result = $this->validator->validate($stored, $event['recurrence'] ?? [], $form);
        $parishId = (int) ($result->values['parish_id'] ?? 0);
        $errors = $result->errors;
        if (! $result->hasErrors() && ! isset($parishes[$parishId])) {
            $errors['parish_id'] = __('Choose one of your parishes.', 'adct-parish-intake');
        }
        $venueId = (int) ($result->values['venue_id'] ?? 0);
        if ($errors === [] && $venueId > 0 && ! $this->portal->venueIn($venueId, $parishId)) {
            $errors['venue_id'] = __('That venue does not belong to the parish you chose. Leave it blank if unsure.', 'adct-parish-intake');
        }
        if ($event === null && $errors === [] && $this->isOver($result->values, $result->recurrence)) {
            $errors['event_date'] = __('That date has already passed. Please check the date.', 'adct-parish-intake');
        }
        // Only a new event takes a poster: a change goes live without anyone looking at it first (ADR 0036, 0037).
        $poster = $event === null ? $this->posters?->read() : null;
        if (is_string($poster)) {
            $errors[PosterUpload::FIELD] = $poster;
        } elseif ($poster !== null && $errors !== []) {
            $errors[PosterUpload::FIELD] = __('Please choose the poster again: a browser does not keep it when the form comes back.', 'adct-parish-intake');
        }
        if ($errors !== []) {
            echo $this->form($result->submittedInputs() ?: $form, $errors, $parishes, $event === null ? null : $eventId); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the form

            return;
        }
        if ($event !== null && $result->changedFields === []) {
            $this->redirect('unchanged');
        }
        $kind = $event === null ? 'new' : 'update';
        $this->redirect($this->save($user, $parishId, $result->values, $result->recurrence, $kind, $event === null ? null : $eventId, [
            'changed_fields' => $result->changedFields,
        ], $poster));
    }

    /**
     * A one-off event that ended before today in the archdiocese's timezone; a series may start in the past.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     */
    private function isOver(array $fields, array $recurrence): bool
    {
        $last = (string) (($fields['event_end_date'] ?? '') ?: ($fields['event_date'] ?? ''));

        return $this->clock !== null && $last !== '' && $recurrence === [] && ($fields['rdates'] ?? []) === []
            && $last < $this->clock->now()->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('Y-m-d');
    }

    /** Cancels a published event: at once for a verified contact (approvers are told and can revert), else an approver decides. */
    public function handleCancel(): void
    {
        [$user, $parishes] = $this->requireContact();
        $this->verifyNonce(self::CANCEL_ACTION);
        $eventId = absint(CandidateReview::postText('event_id'));
        $event = $this->portal->event($eventId, array_keys($parishes))
            ?? CandidateReview::fail('That event is not one of your parish events.', 404);
        if (CandidateFieldSet::statusFlagOf($event['fields']) === 'cancelled') {
            CandidateReview::fail('That event is already cancelled.', 409);
        }
        $reason = substr(sanitize_textarea_field(CandidateReview::postText('reason')), 0, 500);
        $this->redirect($this->save($user, $event['parish_id'], ['status_flag' => 'cancelled'] + $event['fields'], $event['recurrence'], 'cancellation', $eventId, [
            'reason' => $reason,
        ]));
    }

    /**
     * Rate-limits, asks the authority about a change, saves the candidate with its confirmation, and publishes
     * only an allowed contact change. Returns the outcome for the redirect.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     * @param array<string, mixed> $details
     */
    private function save(\WP_User $user, int $parishId, array $fields, array $recurrence, string $kind, ?int $eventId, array $details, ?PreparedEmailAttachment $poster = null): string
    {
        if (! $this->limiter->allowPortalSubmission((int) $user->ID)) {
            CandidateReview::fail('You have sent a lot of events in the last hour. Please wait a while and try again.', 429);
        }
        $email = (string) $user->user_email;
        $instant = $eventId !== null && $this->authority->allowsContactChange(
            ['parish_id' => $parishId, 'match_kind' => $kind, 'match_event_id' => $eventId, 'approved_by' => $email, 'source' => 'portal'],
            SenderLookup::fromRows($email, $this->contacts->findByEmail($email))
        );
        $stored = null;
        try {
            $stored = $poster === null ? null : $this->posters?->store($poster);
            $id = $this->portal->submit($parishId, $fields, $recurrence, $kind, $eventId, $email, $instant, $details, $stored);
        } catch (DomainException $refusal) {
            CandidateReview::fail($refusal->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Portal submission failed: ' . $failure->getMessage());
            if ($stored !== null) {
                $this->posters?->discard($stored); // no row points at it
            }
            CandidateReview::fail('Your event could not be saved. Please try again in a moment.', 500);
        }
        if ($instant) {
            try {
                $this->publisher->publish($id);

                return 'published';
            } catch (Throwable $failure) {
                // The candidate is saved and approved; a reviewer can retry publishing from the queue.
                error_log('[ADCT Parish Intake] Portal change ' . $id . ' could not be published: ' . $failure->getMessage());
            }
        }

        return $kind === 'cancellation' ? 'cancel' : ($kind === 'update' ? 'change' : 'submitted');
    }

    /**
     * The signed-in parish contact and their parishes, or the sentence to show instead.
     *
     * @return array{\WP_User, array<int, string>}|string
     */
    private function contact(): array|string
    {
        $user = wp_get_current_user();
        if (! CandidateReview::isActive($user) || ! in_array('parish_contact', (array) $user->roles, true)) {
            return __('My events is for parish contacts. Please sign in with the link emailed to you.', 'adct-parish-intake');
        }
        $parishes = $this->portal->parishesFor((int) $user->ID, (string) $user->user_email);

        return $parishes === []
            ? __('Your account is not linked to a parish yet. Please ask the archdiocese to link it.', 'adct-parish-intake')
            : [$user, $parishes];
    }

    /** @return array{\WP_User, array<int, string>} */
    private function requireContact(): array
    {
        $contact = is_user_logged_in() ? $this->contact() : __('Please sign in again.', 'adct-parish-intake');

        return is_string($contact) ? CandidateReview::fail($contact, 403) : $contact;
    }

    /** @param array<int, string> $parishes */
    private function listing(array $parishes): string
    {
        $ids = array_keys($parishes);
        $pending = $this->portal->pending($ids);
        $waiting = [];
        foreach ($pending as $row) {
            if ((int) ($row['match_event_id'] ?? 0) > 0 && $row['status'] === 'awaiting_approval') {
                $waiting[(int) $row['match_event_id']] = true;
            }
        }
        $html = '<div class="adct-my-events">' . $this->notice()
            . '<p><a class="wp-button button button-primary" href="' . esc_url($this->url(['new'])) . '">'
            . esc_html__('Submit a new event', 'adct-parish-intake') . '</a></p>'
            . '<h2>' . esc_html__('Your events', 'adct-parish-intake') . '</h2>';
        $events = $this->portal->events($ids);
        if ($events === []) {
            $html .= '<p>' . esc_html__('No upcoming or recent events yet.', 'adct-parish-intake') . '</p>';
        } else {
            $html .= self::tableHead([__('Event', 'adct-parish-intake'), __('Parish', 'adct-parish-intake'), __('Date', 'adct-parish-intake'), __('Status', 'adct-parish-intake'), __('Actions', 'adct-parish-intake')]);
            foreach ($events as $row) {
                $id = (int) $row['id'];
                $cancelled = ($row['status_flag'] ?? '') === 'cancelled';
                $status = isset($waiting[$id]) ? __('Change waiting for approval', 'adct-parish-intake')
                    : ($cancelled ? __('Cancelled', 'adct-parish-intake') : __('Published', 'adct-parish-intake'));
                $actions = [];
                if (! isset($waiting[$id]) && ! $cancelled) {
                    $actions[] = '<a href="' . esc_url($this->url(['edit', $id])) . '">' . esc_html__('Edit', 'adct-parish-intake') . '</a>';
                    $actions[] = '<a href="' . esc_url($this->url(['cancel', $id])) . '">' . esc_html__('Cancel', 'adct-parish-intake') . '</a>';
                }
                $actions[] = '<a href="' . esc_url($this->url(['duplicate', $id])) . '">' . esc_html__('Duplicate', 'adct-parish-intake') . '</a>';
                $html .= '<tr><td>' . esc_html((string) $row['title']) . '</td>'
                    . '<td>' . esc_html($parishes[(int) $row['parish_id']] ?? '') . '</td>'
                    . '<td>' . esc_html(self::when((string) (($row['next_start'] ?? '') ?: ($row['last_start'] ?? '')))) . '</td>'
                    . '<td>' . esc_html($status) . '</td><td>' . implode(' | ', $actions) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($pending !== []) {
            $html .= '<h2>' . esc_html__('Waiting for approval or confirmation', 'adct-parish-intake') . '</h2>'
                . self::tableHead([__('Event', 'adct-parish-intake'), __('Parish', 'adct-parish-intake'), __('What', 'adct-parish-intake'), __('Status', 'adct-parish-intake')]);
            foreach ($pending as $row) {
                $title = CandidateFieldSet::stringValue(CandidateFieldSet::decodeFields($row['fields'] ?? null)['title'] ?? '');
                $html .= '<tr><td>' . esc_html($title !== '' ? $title : __('(No title yet)', 'adct-parish-intake')) . '</td>'
                    . '<td>' . esc_html($parishes[(int) $row['parish_id']] ?? '') . '</td>'
                    . '<td>' . esc_html(match ((string) $row['match_kind']) {
                        'update' => __('Change', 'adct-parish-intake'),
                        'cancellation' => __('Cancellation', 'adct-parish-intake'),
                        'postponement' => __('Postponement', 'adct-parish-intake'),
                        default => __('New event', 'adct-parish-intake'),
                    }) . '</td><td>' . esc_html($row['status'] === 'awaiting_approval'
                        ? __('Waiting for approval', 'adct-parish-intake')
                        : __('Waiting for the sender to confirm the emailed preview', 'adct-parish-intake')) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        return $html . '</div>';
    }

    /**
     * The shared edit form in portal mode: same fields and validator as a reviewer's edit.
     *
     * @param array<string, mixed> $inputs
     * @param array<string, string> $errors
     * @param array<int, string> $parishes
     */
    private function form(array $inputs, array $errors, array $parishes, ?int $eventId): string
    {
        $choices = [];
        foreach ($parishes as $id => $name) {
            $choices[] = ['id' => $id, 'name' => $name];
        }
        ob_start();
        echo '<div class="adct-my-events"><h2>' . esc_html($eventId === null ? __('Submit an event', 'adct-parish-intake') : __('Change this event', 'adct-parish-intake')) . '</h2>'
            . '<p>' . esc_html($eventId === null
                ? __('Your dean or an archdiocese reviewer approves new events before they appear on the events page.', 'adct-parish-intake')
                : __('As a verified contact of the parish your change goes live straight away. Your dean and the reviewers are told and can undo it.', 'adct-parish-intake')) . '</p>';
        (new CandidateEditForm())->render(
            $inputs,
            $errors,
            $choices,
            ['action' => self::SUBMIT_ACTION, 'event_id' => $eventId ?? 0, CandidateEditForm::RETURN_FIELD => $this->url([])],
            self::SUBMIT_ACTION,
            self::NONCE,
            true,
            false,
            null,
            'Reject',
            $eventId === null ? __('Send for approval', 'adct-parish-intake') : __('Save change', 'adct-parish-intake'),
            [],
            $eventId !== null || $this->posters === null ? null : sprintf(
                /* translators: %d: size in megabytes. */
                __('Optional. A JPG, PNG or WebP picture up to %d MB, shown with the event once it is approved. Still type the details above: nothing is read from the picture.', 'adct-parish-intake'),
                $this->posters->maxMegabytes()
            )
        );
        echo '<p><a href="' . esc_url($this->url([])) . '">' . esc_html__('Back to My events', 'adct-parish-intake') . '</a></p></div>';

        return (string) ob_get_clean();
    }

    /** @param array{id: int, title: string} $event */
    private function cancelForm(array $event): string
    {
        return '<div class="adct-my-events"><h2>' . esc_html(sprintf(
            /* translators: %s: event title. */
            __('Cancel "%s"', 'adct-parish-intake'),
            $event['title']
        )) . '</h2><p>' . esc_html__('The event will show as cancelled on the events page and in calendars straight away. Your dean and the reviewers are told and can undo it.', 'adct-parish-intake') . '</p>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::CANCEL_ACTION) . '" />'
            . '<input type="hidden" name="event_id" value="' . esc_attr((string) $event['id']) . '" />'
            . wp_nonce_field(self::CANCEL_ACTION, self::NONCE, true, false)
            . '<p><label for="adct_pi_cancel_reason">' . esc_html__('Reason (optional, kept in the record)', 'adct-parish-intake') . '</label><br />'
            . '<textarea id="adct_pi_cancel_reason" name="reason" rows="2" maxlength="500"></textarea></p>'
            . '<p><button type="submit" class="wp-button button button-primary">' . esc_html__('Cancel this event', 'adct-parish-intake') . '</button> '
            . '<a href="' . esc_url($this->url([])) . '">' . esc_html__('Back to My events', 'adct-parish-intake') . '</a></p></form></div>';
    }

    private function verifyNonce(string $action): void
    {
        $nonce = sanitize_text_field(CandidateReview::postText(self::NONCE));
        if ($nonce === '' || ! wp_verify_nonce($nonce, $action)) {
            CandidateReview::fail('That form has expired. Please reload the page and try again.', 403);
        }
    }

    private function redirect(string $outcome): never
    {
        wp_safe_redirect(add_query_arg(['adct_pi_portal_done' => $outcome], $this->url([])));
        exit;
    }

    /** @param array{0?: string, 1?: int} $view the page, or one form on it */
    private function url(array $view): string
    {
        // The page being shown is its own address. A post comes from it: by its referrer, or, when the form came back
        // with errors and was sent again from admin-post.php, by the address that form carries.
        $shown = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
        $carried = CandidateReview::postText(CandidateEditForm::RETURN_FIELD);
        $referer = $shown ? '' : (CandidateEditForm::isLocalPath($carried) ? $carried : wp_get_referer());
        $base = is_string($referer) && $referer !== ''
            ? remove_query_arg([self::VIEW, 'event', 'adct_pi_portal_done'], $referer)
            : remove_query_arg([self::VIEW, 'event', 'adct_pi_portal_done']);
        if ($view === []) {
            return $base;
        }

        return add_query_arg(array_filter([self::VIEW => $view[0], 'event' => $view[1] ?? null]), $base);
    }

    private function notice(): string
    {
        $text = match (sanitize_key(self::query('adct_pi_portal_done'))) {
            'submitted' => __('Thank you. Your event has been sent for approval.', 'adct-parish-intake'),
            'change' => __('Thank you. Your change has been sent for approval.', 'adct-parish-intake'),
            'cancel' => __('Thank you. Your cancellation has been sent for approval.', 'adct-parish-intake'),
            'published' => __('Thank you. Your change is now on the events page.', 'adct-parish-intake'),
            'unchanged' => __('Nothing was changed, so nothing was sent.', 'adct-parish-intake'),
            default => '',
        };

        return $text === '' ? '' : '<div class="notice notice-info"><p>' . esc_html($text) . '</p></div>';
    }

    private static function query(string $key): string
    {
        return is_string($_GET[$key] ?? null) ? (string) wp_unslash($_GET[$key]) : '';
    }

    private static function box(string $escaped): string
    {
        return '<div class="adct-my-events"><p>' . $escaped . '</p></div>';
    }

    /** @param list<string> $headings */
    private static function tableHead(array $headings): string
    {
        return '<table class="widefat striped adct-my-events-table"><thead><tr><th scope="col">'
            . implode('</th><th scope="col">', array_map('esc_html', $headings)) . '</th></tr></thead><tbody>';
    }

    /** A stored UTC instant in the archdiocese's timezone. */
    private static function when(string $utc): string
    {
        try {
            return trim($utc) === '' ? '' : (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Africa/Johannesburg'))->format('D d/m/Y H:i');
        } catch (\Exception) {
            return '';
        }
    }
}
