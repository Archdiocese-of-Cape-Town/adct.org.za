<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish\Events;

use ADCT\ParishIntake\Core\Directory\Venue;
use ADCT\ParishIntake\Core\Events\EventDetails;
use ADCT\ParishIntake\Core\Events\EventValidationResult;
use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Events\RRulePresetMapper;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Publish\SourceAttachment;
use ADCT\ParishIntake\Publish\SourceMaterialStore;
use ADCT\ParishIntake\Review\Attachments\PosterImages;
use ADCT\ParishIntake\Ops\SubjectAuditPanel;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Directory\VenueRepository;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * The adct_event edit screen: the details box (validated by EventValidator on save and on REST writes),
 * the source-material and audit boxes, and the admin list's columns and filters.
 */
final class EventEditor
{
    public const FORM_KEY = 'adct_event';
    public const NONCE_FIELD = 'adct_event_meta_nonce';
    public const NONCE_ACTION_PREFIX = 'adct_pi_save_event_meta_';
    public const FEATURED_OVERRIDE_META = '_adct_pi_featured_override';

    // Issue #172: add and remove are separate admin-post actions with separate nonces, shared with nothing else.
    public const PROMOTE_SOURCE_MATERIAL_ACTION = 'adct_pi_promote_event_source_material';
    public const PROMOTE_SOURCE_MATERIAL_NONCE = 'adct_pi_promote_event_source_material_nonce';
    public const REMOVE_SOURCE_MATERIAL_ACTION = 'adct_pi_remove_event_source_material';
    public const REMOVE_SOURCE_MATERIAL_NONCE = 'adct_pi_remove_event_source_material_nonce';

    private const MAX_INPUT_LENGTH = 32768;
    private const STATUSES = ['scheduled' => 'Scheduled', 'cancelled' => 'Cancelled', 'postponed' => 'Postponed'];
    private const WEEKDAYS = ['MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday', 'FR' => 'Friday', 'SA' => 'Saturday', 'SU' => 'Sunday'];
    private const PRESETS = [
        'none' => 'Does not repeat',
        'weekly' => 'Weekly on a weekday',
        'monthly_ordinal' => 'Monthly on an ordinal weekday',
        'monthly_day' => 'Monthly on a day of the month',
        'custom' => 'Custom RRULE',
    ];
    /** The meta a REST write may set; contact and source fields are refused outright. */
    private const REST_META_FIELDS = ['parish_id', 'venue_id', 'start_local', 'end_local', 'all_day', 'rrule', 'exdates', 'rdates', 'featured', 'status_flag'];
    private const STORED_META = [...self::REST_META_FIELDS, 'source_candidate_id', 'contact'];
    private const TRUE_VALUES = [true, 1, '1', 'on', 'true'];
    private const FALSE_VALUES = [false, 0, '0', '', null, 'false', 'off'];

    /** @var array<int, string>|null */
    private ?array $parishNames = null;

    public function __construct(
        private ParishRepository $parishes,
        private VenueRepository $venues,
        private EventValidator $validator,
        private RRulePresetMapper $presetMapper,
        private DateTimeZone $timezone,
        private ClockInterface $clock,
        private ?SubjectAuditPanel $auditPanel = null,
        private ?SourceMaterialStore $sourceMaterial = null,
        private ?AttachmentRepository $attachments = null,
        private ?PosterImages $candidates = null
    ) {
    }

    public function registerMetaBox(): void
    {
        add_meta_box('adct_event_details', 'Event details', [$this, 'renderMetaBox'], EventPostType::POST_TYPE, 'normal', 'high');
        // Optional boxes appear only when wired: a control that cannot work is worse than none.
        if ($this->sourceMaterial !== null) {
            add_meta_box('adct_event_source_material', 'Source material', [$this, 'renderSourceMaterialMetaBox'], EventPostType::POST_TYPE, 'normal', 'low');
        }
        if ($this->auditPanel !== null) {
            add_meta_box('adct_event_audit', 'Audit trail', [$this, 'renderAuditMetaBox'], EventPostType::POST_TYPE, 'normal', 'low');
        }
        foreach (['normal', 'advanced', 'side'] as $context) {
            remove_meta_box('postcustom', EventPostType::POST_TYPE, $context);
        }
    }

    /** Read-only, in its own box with no form or nonce (issue #58). */
    public function renderAuditMetaBox(\WP_Post $post): void
    {
        if ($this->auditPanel !== null && current_user_can('edit_post', $post->ID)) {
            $this->auditPanel->render(AuditSubjectType::EVENT, (int) $post->ID, 'Audit trail');
        }
    }

    public function renderMetaBox(\WP_Post $post): void
    {
        if (! current_user_can('edit_post', $post->ID)) {
            return;
        }
        $values = $this->savedFormValues($post->ID);
        $state = $this->validationState($post->ID);
        if (is_array($state['input'] ?? null)) {
            $values = array_replace($values, $state['input']);
        }
        $value = static fn (string $key): string => is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
        $contact = static fn (string $key): string => is_array($values['contact'] ?? null) && is_scalar($values['contact'][$key] ?? null)
            ? (string) $values['contact'][$key] : '';

        $parishOptions = ['' => 'No specific parish (archdiocese-wide)'];
        $this->parishNames = [];
        foreach ($this->parishes->findForEventEditor() as $parish) {
            $this->parishNames[(int) $parish['id']] = (string) $parish['name'];
            $parishOptions[(string) $parish['id']] = $parish['name'] . ((string) $parish['status'] !== 'active' ? ' (inactive)' : '');
        }
        $venueOptions = '<option value="" data-parish-id=""' . self::selected($value('venue_id'), '') . '>No venue selected</option>';
        foreach ($this->venues->findForEventEditor() as $venue) {
            $label = $venue->name . ' — ' . ($this->parishLabel($venue->parishId) ?? 'Unknown parish')
                . ($venue->status !== Venue::ACTIVE ? ' (inactive)' : '');
            $venueOptions .= '<option value="' . esc_attr((string) $venue->id) . '" data-parish-id="' . esc_attr((string) $venue->parishId) . '"'
                . self::selected($value('venue_id'), (string) $venue->id) . '>' . esc_html($label) . '</option>';
        }
        $dateHelp = '<p class="description">Enter one local date and time per line (YYYY-MM-DDTHH:MM).</p>';
        $contactInput = fn (string $key, string $label, string $type, int $max): string => '<p><label for="adct-event-contact-' . $key . '">' . $label . '</label><br />'
            . '<input id="adct-event-contact-' . $key . '" name="adct_event[contact][' . $key . ']" type="' . $type . '" maxlength="' . $max . '" value="' . esc_attr($contact($key)) . '" /></p>';

        wp_nonce_field(self::NONCE_ACTION_PREFIX . $post->ID, self::NONCE_FIELD);
        echo '<div id="adct-event-details-box"><table class="form-table" role="presentation"><tbody>';
        self::row('Parish', 'adct-event-parish', self::select('adct-event-parish', 'parish_id', $parishOptions, $value('parish_id')));
        self::row('Venue', 'adct-event-venue', '<select id="adct-event-venue" name="adct_event[venue_id]">' . $venueOptions . '</select>');
        self::row('Start', 'adct-event-start', self::input('adct-event-start', 'start_local', 'datetime-local', $value('start_local')));
        self::row('End', 'adct-event-end', self::input('adct-event-end', 'end_local', 'datetime-local', $value('end_local'))
            . '<p class="description">Times use the site\'s local timezone.</p>'
            . self::checkbox('all_day', $value('all_day'), 'All-day event')
            . '<p class="description">All-day events use the selected date at local midnight; the start and end dates are inclusive.</p>');
        self::row('Recurrence', 'adct-event-recurrence', self::select('adct-event-recurrence', 'recurrence_preset', self::PRESETS, $value('recurrence_preset'))
            . '<p id="adct-event-weekday-row"><label for="adct-event-weekday">Weekday</label>'
            . self::select('adct-event-weekday', 'weekday', self::WEEKDAYS, $value('weekday')) . '</p>'
            . '<p id="adct-event-ordinal-row"><label for="adct-event-ordinal">Monthly position</label>'
            . self::select('adct-event-ordinal', 'ordinal', ['1' => 'First', '2' => 'Second', '3' => 'Third', '4' => 'Fourth', '-1' => 'Last'], $value('ordinal')) . '</p>'
            . '<p id="adct-event-month-day-row"><label for="adct-event-month-day">Day of month</label>'
            . '<input id="adct-event-month-day" name="adct_event[month_day]" type="number" min="1" max="31" value="' . esc_attr($value('month_day')) . '" /></p>'
            . '<p id="adct-event-custom-rule-row"><label for="adct-event-custom-rule">RRULE</label><br />'
            . '<textarea id="adct-event-custom-rule" name="adct_event[rrule_custom]" rows="2" class="large-text code" maxlength="512">' . esc_textarea($value('rrule_custom')) . '</textarea>'
            . '<span class="description">Supported parts: FREQ, INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY, BYMONTH and BYSETPOS.</span></p>'
            . '<p>RRULE: <code id="adct-event-rrule-preview">' . esc_html($this->rule($value) ?? 'None') . '</code></p>');
        self::row('Excluded dates', 'adct-event-exdates', '<textarea id="adct-event-exdates" name="adct_event[exdates]" rows="3" class="large-text code">'
            . esc_textarea($value('exdates_text')) . '</textarea>' . $dateHelp);
        self::row('Additional dates', 'adct-event-rdates', '<textarea id="adct-event-rdates" name="adct_event[rdates]" rows="3" class="large-text code">'
            . esc_textarea($value('rdates_text')) . '</textarea>' . $dateHelp);
        self::row('Publication', null, self::checkbox('featured', $value('featured'), 'Featured event')
            . '<p><label for="adct-event-status">Status</label>' . self::select('adct-event-status', 'status_flag', self::STATUSES, $value('status_flag')) . '</p>');
        self::row('Contact details', null, $contactInput('name', 'Name', 'text', 191) . $contactInput('email', 'Email', 'email', 254)
            . $contactInput('phone', 'Phone', 'tel', 64)
            . '<p class="description">Contact details are visible only to users who can edit this event and are not exposed in the public REST API.</p>');
        echo '</tbody></table></div>';
        ?>
        <script>
        (function () {
            var box = document.getElementById('adct-event-details-box');
            if (!box) {
                return;
            }
            var parish = document.getElementById('adct-event-parish');
            var venue = document.getElementById('adct-event-venue');
            var preset = document.getElementById('adct-event-recurrence');
            var weekday = document.getElementById('adct-event-weekday');
            var ordinal = document.getElementById('adct-event-ordinal');
            var monthDay = document.getElementById('adct-event-month-day');
            var customRule = document.getElementById('adct-event-custom-rule');
            var preview = document.getElementById('adct-event-rrule-preview');
            function updateVenues() {
                Array.prototype.forEach.call(venue.options, function (option) {
                    var visible = !option.value || option.getAttribute('data-parish-id') === parish.value;
                    option.hidden = !visible;
                    if (!visible && option.selected) {
                        venue.value = '';
                    }
                });
            }
            function updateRecurrence() {
                var selected = preset.value;
                document.getElementById('adct-event-weekday-row').hidden = selected !== 'weekly' && selected !== 'monthly_ordinal';
                document.getElementById('adct-event-ordinal-row').hidden = selected !== 'monthly_ordinal';
                document.getElementById('adct-event-month-day-row').hidden = selected !== 'monthly_day';
                document.getElementById('adct-event-custom-rule-row').hidden = selected !== 'custom';
                var rule = '';
                if (selected === 'weekly') {
                    rule = 'FREQ=WEEKLY;BYDAY=' + weekday.value;
                } else if (selected === 'monthly_ordinal') {
                    rule = 'FREQ=MONTHLY;BYDAY=' + ordinal.value + weekday.value;
                } else if (selected === 'monthly_day' && monthDay.value) {
                    rule = 'FREQ=MONTHLY;BYMONTHDAY=' + monthDay.value;
                } else if (selected === 'custom') {
                    rule = customRule.value.trim();
                }
                preview.textContent = rule || 'None';
            }
            parish.addEventListener('change', updateVenues);
            [preset, weekday, ordinal, monthDay, customRule].forEach(function (field) {
                field.addEventListener('change', updateRecurrence);
                field.addEventListener('input', updateRecurrence);
            });
            updateVenues();
            updateRecurrence();
        })();
        </script>
        <?php
    }

    /**
     * Promoted source material, and files from this event's own notice that may still be added (issue #172).
     * The offer follows provenance only: source_candidate_id -> its message -> that message's attachments.
     */
    public function renderSourceMaterialMetaBox(\WP_Post $post): void
    {
        if ($this->sourceMaterial === null || ! current_user_can('edit_post', $post->ID)) {
            return;
        }
        $eventId = (int) $post->ID;
        $promoted = $this->sourceMaterial->forEvent($eventId);
        [$offer, $unavailable] = $this->partitionOffer($eventId, array_map(static fn (SourceAttachment $item): int => $item->attachmentId, $promoted));
        $action = esc_url(admin_url('admin-post.php'));

        echo '<div id="adct-event-source-material-box">';
        if ($promoted === []) {
            echo '<p class="adct-event-source-material__empty">Nothing has been published with this event yet.</p>';
        } else {
            echo '<p class="adct-event-source-material__intro">Published with this event. Removing one only hides it &mdash; '
                . 'the stored original is kept, and it can be published again.</p>'
                . '<table class="widefat striped adct-event-source-material__table"><thead><tr><th scope="col">File</th><th scope="col">Role</th>'
                . '<th scope="col"><span class="screen-reader-text">Remove</span></th></tr></thead><tbody>';
            foreach ($promoted as $item) {
                echo '<tr><td>' . esc_html($item->originalFilename) . '</td><td>' . esc_html($this->roleLabel($item->role)) . '</td><td>'
                    . '<form method="post" action="' . $action . '">'
                    . self::hidden('action', self::REMOVE_SOURCE_MATERIAL_ACTION) . self::hidden('event_id', (string) $eventId)
                    . self::hidden('media_id', (string) $item->mediaId);
                wp_nonce_field(self::REMOVE_SOURCE_MATERIAL_ACTION, self::REMOVE_SOURCE_MATERIAL_NONCE);
                echo '<button type="submit" class="button-link-delete">' . esc_html__('Remove', 'adct-parish-intake') . '</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        if ($offer === [] && $unavailable === []) {
            echo '<p class="adct-event-source-material__none-to-add">'
                . esc_html__('This event was not published from an intake email, so it has no source material to publish.', 'adct-parish-intake') . '</p>';
        } elseif ($unavailable !== []) {
            // HEIC/HEIF arrive but no browser renders them, so they are listed rather than hidden.
            echo '<p class="adct-event-source-material__unavailable">'
                . esc_html__('Some files arrived with this notice but cannot be published:', 'adct-parish-intake')
                . ' <span class="adct-event-source-material__unavailable-list">' . esc_html(implode(', ', $unavailable)) . '</span></p>';
        }
        if ($offer !== []) {
            echo '<form method="post" action="' . $action . '" class="adct-event-source-material__add">'
                . self::hidden('action', self::PROMOTE_SOURCE_MATERIAL_ACTION) . self::hidden('event_id', (string) $eventId);
            wp_nonce_field(self::PROMOTE_SOURCE_MATERIAL_ACTION, self::PROMOTE_SOURCE_MATERIAL_NONCE);
            echo '<label class="screen-reader-text" for="adct-event-source-material-file">' . esc_html__('File from this event\'s notice', 'adct-parish-intake') . '</label>'
                . '<select id="adct-event-source-material-file" name="attachment_id">';
            foreach ($offer as $file) {
                echo '<option value="' . esc_attr((string) $file['id']) . '">' . esc_html($file['filename']) . '</option>';
            }
            echo '</select><label class="screen-reader-text" for="adct-event-source-material-role">' . esc_html__('Role', 'adct-parish-intake') . '</label>'
                . '<select id="adct-event-source-material-role" name="role">';
            foreach (SourceAttachment::ROLES as $role) {
                echo '<option value="' . esc_attr($role) . '">' . esc_html($this->roleLabel($role)) . '</option>';
            }
            echo '</select><button type="submit" class="button">' . esc_html__('Publish with this event', 'adct-parish-intake') . '</button></form>';
        }
        echo '</div>';
    }

    /** Guard order: nonce, ids, post type, capability, role, then the event's own offer, before the store. */
    public function handlePromoteSourceMaterial(): void
    {
        check_admin_referer(self::PROMOTE_SOURCE_MATERIAL_ACTION, self::PROMOTE_SOURCE_MATERIAL_NONCE);
        $eventId = $this->guardedEventId();
        $attachmentId = absint($this->posted('attachment_id'));
        if ($attachmentId < 1) {
            $this->refuse('That request is not valid.', 400);
        }
        if (! in_array(trim($this->posted('role')), SourceAttachment::ROLES, true)) {
            $this->refuse('That file cannot be published in the role requested.', 400);
        }
        // Rendering the offer is not authorisation: a crafted POST may name any attachment.
        if (! in_array($attachmentId, array_column($this->partitionOffer($eventId, [])[0], 'id'), true)) {
            $this->refuse('That file is not published with this event.', 404);
        }
        try {
            $this->sourceMaterial?->promote($eventId, $attachmentId, trim($this->posted('role')));
        } catch (DomainException $failure) {
            wp_die(esc_html($failure->getMessage()), '', ['response' => 409]);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Source material promotion failed: ' . $failure->getMessage());
            $this->refuse('That file could not be published with the event. Try again in a moment.', 500);
        }
        $this->backToEvent($eventId);
    }

    /** Hides one promoted file; the stored original stays. The media id must be one this event has promoted. */
    public function handleRemoveSourceMaterial(): void
    {
        check_admin_referer(self::REMOVE_SOURCE_MATERIAL_ACTION, self::REMOVE_SOURCE_MATERIAL_NONCE);
        $eventId = $this->guardedEventId();
        $mediaId = absint($this->posted('media_id'));
        if ($mediaId < 1) {
            $this->refuse('That request is not valid.', 400);
        }
        $promoted = array_map(static fn (SourceAttachment $item): int => $item->mediaId, $this->sourceMaterial?->forEvent($eventId) ?? []);
        if (! in_array($mediaId, $promoted, true)) {
            $this->refuse('That file is not published with this event.', 404);
        }
        try {
            $this->sourceMaterial?->remove($eventId, $mediaId);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Source material removal failed: ' . $failure->getMessage());
            $this->refuse('That file could not be removed from the event. Try again in a moment.', 500);
        }
        $this->backToEvent($eventId);
    }

    public function handleSavePost(int $postId, \WP_Post $post, bool $update): void
    {
        if ($post->post_type !== EventPostType::POST_TYPE || wp_is_post_revision($postId) || wp_is_post_autosave($postId)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || ! current_user_can('edit_post', $postId)) {
            return;
        }
        $rawForm = $_POST[self::FORM_KEY] ?? null;
        $nonce = $_POST[self::NONCE_FIELD] ?? null;
        if (! is_array($rawForm) || ! is_scalar($nonce)
            || ! wp_verify_nonce((string) wp_unslash((string) $nonce), self::NONCE_ACTION_PREFIX . $postId)) {
            return;
        }
        [$details, $input, $errors] = $this->detailsFromForm($postId, wp_unslash($rawForm));
        $validation = $this->validator->validate($details);
        $errors = $this->allErrors($errors, $validation);
        if ($errors !== []) {
            if (! set_transient($this->validationKey($postId), ['input' => $input, 'errors' => $errors], 900)
                && get_transient($this->validationKey($postId)) === false) {
                error_log('[ADCT Parish Intake] Could not retain invalid event input for the editing user.');
            }
            return;
        }
        $this->persistMeta($postId, $validation->values);
        update_post_meta($postId, self::FEATURED_OVERRIDE_META, '1');
        delete_transient($this->validationKey($postId));
    }

    public function markRestFeaturedChoice(\WP_Post $post, \WP_REST_Request $request): void
    {
        $meta = $request->get_param('meta');
        if ($post->post_type === EventPostType::POST_TYPE && current_user_can('edit_post', $post->ID)
            && is_array($meta) && array_key_exists('featured', $meta)) {
            update_post_meta($post->ID, self::FEATURED_OVERRIDE_META, '1');
        }
    }

    /** Validate a REST write's meta merged over the stored values, and hand back the normalised meta. */
    public function validateRestRequest(mixed $preparedPost, \WP_REST_Request $request): mixed
    {
        $incoming = $request->get_param('meta');
        if ($incoming === null || $incoming === []) {
            return $preparedPost;
        }
        if ($incoming instanceof \stdClass) {
            $incoming = get_object_vars($incoming);
        }
        $refusal = match (true) {
            ! is_array($incoming) => ['adct_event_invalid_meta', 'Event metadata must be an object.'],
            array_key_exists('contact', $incoming) => ['adct_event_private_contact', 'Contact details cannot be read or changed through the REST API.'],
            array_key_exists('source_candidate_id', $incoming) => ['adct_event_internal_source', 'The source candidate link can only be set by the publishing workflow.'],
            // A REST write could neither copy the file nor name the person in the audit log.
            array_key_exists('source_attachment_ids', $incoming) => ['adct_event_source_material_manual',
                'Source material is promoted from the review queue or the event editor, which record who did it.'],
            default => null,
        };
        if ($refusal !== null) {
            return new \WP_Error($refusal[0], $refusal[1], ['status' => 400]);
        }
        $postId = $preparedPost instanceof \WP_Post ? (int) $preparedPost->ID : absint($request->get_param('id'));
        $values = array_replace($this->storedMetaValues($postId), array_intersect_key($incoming, array_flip(self::REST_META_FIELDS)));
        $errors = [];
        $validation = $this->validator->validate($this->detailsFromMeta($postId, $values, $errors));
        $errors = $this->allErrors($errors, $validation);
        if ($errors !== []) {
            return new \WP_Error('adct_event_invalid_meta', 'Event details are invalid.', ['status' => 400, 'errors' => $errors]);
        }
        foreach (self::REST_META_FIELDS as $field) {
            $value = $validation->values[$field];
            $incoming[$field] = match ($field) {
                'parish_id', 'venue_id' => $value ?? 0,
                'end_local', 'rrule' => $value ?? '',
                default => $value,
            };
        }
        $request->set_param('meta', $incoming);
        return $preparedPost;
    }

    public function filterColumns(array $columns): array
    {
        return [
            'cb' => $columns['cb'] ?? '',
            'title' => $columns['title'] ?? 'Title',
            'event_start' => 'Start',
            'event_next' => 'Next date',
            'event_parish' => 'Parish',
            'event_type' => 'Type',
            'event_recurring' => 'Recurring',
            'event_status' => 'Status',
            'event_featured' => 'Featured',
            'date' => $columns['date'] ?? 'Date',
        ];
    }

    public function renderColumn(string $column, int $postId): void
    {
        $dateFormat = (string) get_option('date_format');
        $dateTimeFormat = $dateFormat . ' ' . (string) get_option('time_format');
        $text = match ($column) {
            'event_start' => (function () use ($postId, $dateFormat, $dateTimeFormat): ?string {
                $start = get_post_meta($postId, 'start_local', true);
                $date = is_string($start) ? $this->parseLocalDateTime($start) : null;
                $allDay = in_array(get_post_meta($postId, 'all_day', true), [true, 1, '1', 'on'], true);
                return $date === null ? null : wp_date($allDay ? $dateFormat : $dateTimeFormat, $date->getTimestamp(), $this->timezone);
            })(),
            'event_next' => ($next = $this->nextOccurrence($postId)) === null ? null
                : wp_date($dateTimeFormat, (new DateTimeImmutable($next, new DateTimeZone('UTC')))->getTimestamp(), $this->timezone),
            'event_parish' => ($parishId = (int) get_post_meta($postId, 'parish_id', true)) > 0
                ? ($this->parishLabel($parishId) ?? 'Unknown parish') : 'Archdiocese-wide',
            'event_type' => is_array($terms = get_the_terms($postId, EventPostType::TAXONOMY))
                ? implode(', ', array_map(static fn (\WP_Term $term): string => $term->name, $terms)) : null,
            'event_recurring' => get_post_meta($postId, 'rrule', true) !== '' ? 'Yes' : 'No',
            'event_status' => is_string($status = get_post_meta($postId, 'status_flag', true)) ? (self::STATUSES[$status] ?? 'Unknown') : 'Unknown',
            'event_featured' => in_array(get_post_meta($postId, 'featured', true), [true, 1, '1', 'on'], true) ? 'Yes' : 'No',
            default => false,
        };
        if ($text !== false) {
            echo $text === null ? '&mdash;' : esc_html((string) $text);
        }
    }

    public function renderListFilters(string $postType): void
    {
        if ($postType !== EventPostType::POST_TYPE || ! current_user_can('edit_adct_events')) {
            return;
        }
        $parishes = ['' => 'All parishes', 'none' => 'Archdiocese-wide'];
        foreach ($this->parishes->findForEventEditor() as $parish) {
            $parishes[(string) $parish['id']] = (string) $parish['name'];
        }
        $filters = [
            'adct_pi_parish' => $parishes,
            'adct_pi_recurring' => ['' => 'All recurrence', 'yes' => 'Recurring', 'no' => 'Once-off'],
            'adct_pi_featured' => ['' => 'All featured', 'yes' => 'Featured', 'no' => 'Not featured'],
            'adct_pi_status' => ['' => 'All event statuses'] + self::STATUSES,
        ];
        foreach ($filters as $key => $options) {
            echo '<label class="screen-reader-text" for="' . esc_attr($key) . '">' . esc_html($options['']) . '</label>'
                . self::select($key, null, $options, $this->query($key), $key);
        }
        echo '<label for="adct_pi_next">Next date</label> <input id="adct_pi_next" type="date" name="adct_pi_next" value="'
            . esc_attr($this->query('adct_pi_next')) . '">';
    }

    public function filterListQuery(\WP_Query $query): void
    {
        if (! is_admin() || ! $query->is_main_query() || $query->get('post_type') !== EventPostType::POST_TYPE
            || ! current_user_can('edit_adct_events')) {
            return;
        }
        $filters = [];
        foreach (['adct_pi_parish', 'adct_pi_recurring', 'adct_pi_featured', 'adct_pi_status', 'adct_pi_next'] as $key) {
            $raw = $_GET[$key] ?? '';
            if (! is_string($raw)) {
                wp_die('Invalid event filter.', '', ['response' => 400]);
            }
            $filters[$key] = sanitize_text_field(wp_unslash($raw));
        }
        $meta = is_array($query->get('meta_query')) ? $query->get('meta_query') : [];
        $missing = static fn (string $key, string ...$blank): array => ['relation' => 'OR', ['key' => $key, 'compare' => 'NOT EXISTS'],
            ...array_map(static fn (string $value): array => ['key' => $key, 'value' => $value, 'compare' => '='], $blank)];

        $parish = $filters['adct_pi_parish'];
        if ($parish === 'none') {
            $meta[] = $missing('parish_id', '0', '');
        } elseif (ctype_digit($parish) && (int) $parish > 0) {
            $meta[] = ['key' => 'parish_id', 'value' => (int) $parish];
        } elseif ($parish !== '') {
            wp_die('Invalid parish filter.', '', ['response' => 400]);
        }
        foreach (['adct_pi_recurring' => 'rrule', 'adct_pi_featured' => 'featured'] as $filter => $key) {
            $value = $filters[$filter];
            if ($value !== '' && ! in_array($value, ['yes', 'no'], true)) {
                wp_die('Invalid event filter.', '', ['response' => 400]);
            }
            if ($value === 'yes') {
                $meta[] = $key === 'featured' ? ['key' => $key, 'value' => '1', 'compare' => '='] : ['key' => $key, 'value' => '', 'compare' => '!='];
            } elseif ($value === 'no') {
                $meta[] = $key === 'featured' ? $missing($key, '', '0') : $missing($key, '');
            }
        }
        $status = $filters['adct_pi_status'];
        if ($status !== '' && ! isset(self::STATUSES[$status])) {
            wp_die('Invalid event status filter.', '', ['response' => 400]);
        }
        if ($status !== '') {
            $meta[] = $status === 'scheduled'
                ? ['relation' => 'OR', ['key' => 'status_flag', 'value' => $status], ['key' => 'status_flag', 'compare' => 'NOT EXISTS']]
                : ['key' => 'status_flag', 'value' => $status];
        }
        if ($meta !== []) {
            $query->set('meta_query', $meta);
        }
        if ($filters['adct_pi_next'] !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $filters['adct_pi_next'], $this->timezone);
            if ($date === false || $date->format('Y-m-d') !== $filters['adct_pi_next']) {
                wp_die('Invalid next date filter.', '', ['response' => 400]);
            }
            $query->set('adct_pi_next_date', $filters['adct_pi_next']);
        }
    }

    /** "Next date" matches an event whose earliest occurrence from now falls on that local date. */
    public function filterNextDateWhere(string $where, \WP_Query $query): string
    {
        $date = $query->get('adct_pi_next_date');
        if (! is_admin() || ! $query->is_main_query() || ! is_string($date) || $date === ''
            || $query->get('post_type') !== EventPostType::POST_TYPE) {
            return $where;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'adct_pi_occurrences';
        return $where . $wpdb->prepare(
            " AND EXISTS (SELECT 1 FROM {$table} next_o WHERE next_o.event_id = {$wpdb->posts}.ID "
            . 'AND next_o.start_local_date = %s AND next_o.start_utc = '
            . "(SELECT MIN(future_o.start_utc) FROM {$table} future_o "
            . "WHERE future_o.event_id = {$wpdb->posts}.ID AND future_o.start_utc >= %s))",
            $date,
            $this->nowUtc()
        );
    }

    public function renderValidationNotice(): void
    {
        $postId = is_admin() && isset($_GET['post']) && is_scalar($_GET['post']) ? absint(wp_unslash((string) $_GET['post'])) : 0;
        if ($postId < 1 || get_post_type($postId) !== EventPostType::POST_TYPE || ! current_user_can('edit_post', $postId)) {
            return;
        }
        $errors = $this->validationState($postId)['errors'] ?? [];
        if (! is_array($errors) || $errors === []) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>Event details were not saved. Correct the following and save again:</strong></p><ul>';
        foreach ($errors as $error) {
            echo '<li>' . esc_html((string) $error) . '</li>';
        }
        echo '</ul></div>';
    }

    /**
     * @param list<int> $alreadyPublished
     * @return array{0: list<array{id: int, filename: string}>, 1: list<string>} files on offer, and files that arrived but cannot be published
     */
    private function partitionOffer(int $eventId, array $alreadyPublished): array
    {
        $candidateId = absint((string) get_post_meta($eventId, 'source_candidate_id', true));
        $messageId = $candidateId > 0 && $this->candidates !== null ? $this->candidates->sourceMessageIdForCandidate($candidateId) : null;
        if ($this->attachments === null || $this->candidates === null || $candidateId < 1) {
            return [[], []];
        }
        // ADR 0037: an event submitted on My events has no email; its poster names the candidate instead.
        $files = $messageId !== null
            ? $this->attachments->findPromotableForMessage($messageId)
            : array_filter(
                $this->attachments->findUploadedForCandidate($candidateId),
                static fn (array $file): bool => trim((string) ($file['storage_path'] ?? '')) !== ''
            );
        $offer = [];
        $unavailable = [];
        foreach ($files as $attachment) {
            $id = (int) ($attachment['id'] ?? 0);
            $filename = (string) ($attachment['filename'] ?? '');
            if ($id < 1 || $filename === '' || in_array($id, $alreadyPublished, true)) {
                continue;
            }
            if (SourceAttachment::isPromotableMimeType((string) ($attachment['mime_type'] ?? ''))) {
                $offer[] = ['id' => $id, 'filename' => $filename];
            } else {
                $unavailable[] = $filename;
            }
        }
        return [$offer, $unavailable];
    }

    /** Both refusals are 403, so the form cannot be used to probe which post ids exist. */
    private function guardedEventId(): int
    {
        $raw = $this->posted('event_id');
        $eventId = is_numeric($raw) ? (int) $raw : 0;
        if ($eventId < 1 || get_post_type($eventId) !== EventPostType::POST_TYPE || ! current_user_can('edit_post', $eventId)) {
            $this->refuse('You are not allowed to change this event.', 403);
        }
        return $eventId;
    }

    private function refuse(string $message, int $status): never
    {
        wp_die(esc_html__($message, 'adct-parish-intake'), '', ['response' => $status]);
    }

    private function posted(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    private function backToEvent(int $eventId): void
    {
        wp_safe_redirect(admin_url('post.php?post=' . $eventId . '&action=edit'));
        exit;
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            SourceAttachment::ROLE_POSTER => __('Poster', 'adct-parish-intake'),
            SourceAttachment::ROLE_BULLETIN => __('Bulletin', 'adct-parish-intake'),
            default => __('Document', 'adct-parish-intake'),
        };
    }

    private function nowUtc(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function nextOccurrence(int $postId): ?string
    {
        global $wpdb;
        $wpdb->last_error = '';
        $next = $wpdb->get_var($wpdb->prepare(
            "SELECT start_utc FROM {$wpdb->prefix}adct_pi_occurrences WHERE event_id = %d AND start_utc >= %s ORDER BY start_utc ASC LIMIT 1",
            $postId,
            $this->nowUtc()
        ));
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not load the next event occurrence: ' . $wpdb->last_error);
        }
        return is_string($next) ? $next : null;
    }

    /**
     * Read the posted form; input is kept as typed so a refused save can be shown again.
     *
     * @param array<string, mixed> $form
     * @return array{0: EventDetails, 1: array<string, mixed>, 2: list<string>}
     */
    private function detailsFromForm(int $postId, array $form): array
    {
        $errors = [];
        $text = function (mixed $value, string $label) use (&$errors): string {
            if (! is_scalar($value)) {
                $errors[] = $label . ' must be text.';
                return '';
            }
            $value = trim((string) $value);
            if (strlen($value) > self::MAX_INPUT_LENGTH) {
                $errors[] = $label . ' is too long.';
                return substr($value, 0, self::MAX_INPUT_LENGTH);
            }
            return $value;
        };
        $checkbox = function (string $key) use ($form, &$errors): string {
            if (! array_key_exists($key, $form) || in_array($form[$key], [false, 0, '0', '', 'false', 'off'], true)) {
                return '';
            }
            if (in_array($form[$key], [true, 1, '1', 'on', 'true'], true)) {
                return '1';
            }
            $errors[] = 'The ' . str_replace('_', ' ', $key) . ' setting must be checked or unchecked.';
            return '';
        };
        $contact = [];
        if (! is_array($form['contact'] ?? [])) {
            $errors[] = 'Event contact details must be entered as text.';
        } else {
            foreach (['name', 'email', 'phone'] as $field) {
                $contact[$field] = $text($form['contact'][$field] ?? '', 'Event contact details');
            }
        }
        $input = [
            'parish_id' => $text($form['parish_id'] ?? '', 'Parish'),
            'venue_id' => $text($form['venue_id'] ?? '', 'Venue'),
            'start_local' => $text($form['start_local'] ?? '', 'Start'),
            'end_local' => $text($form['end_local'] ?? '', 'End'),
            'all_day' => $checkbox('all_day'),
            'recurrence_preset' => $text($form['recurrence_preset'] ?? 'none', 'Recurrence'),
            'weekday' => $text($form['weekday'] ?? 'MO', 'Weekday'),
            'ordinal' => $text($form['ordinal'] ?? '1', 'Monthly position'),
            'month_day' => $text($form['month_day'] ?? '1', 'Day of month'),
            'rrule_custom' => $text($form['rrule_custom'] ?? '', 'Custom RRULE'),
            'exdates_text' => $text($form['exdates'] ?? '', 'Excluded dates'),
            'rdates_text' => $text($form['rdates'] ?? '', 'Additional dates'),
            'featured' => $checkbox('featured'),
            'status_flag' => $text($form['status_flag'] ?? 'scheduled', 'Status'),
            'contact' => $contact,
        ];
        $id = function (string $value, string $label) use (&$errors): ?int {
            if (preg_match('/^\d+$/', $value) === 1 && (int) $value > 0) {
                return (int) $value;
            }
            if ($value !== '' && preg_match('/^0+$/', $value) !== 1) {
                $errors[] = 'Choose a valid ' . $label . ' from the list.';
            }
            return null;
        };
        $dates = function (string $value, string $label) use (&$errors): array {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $value) ?: []), static fn (string $line): bool => $line !== ''));
            if (count($lines) > 500) {
                $errors[] = 'Enter no more than 500 ' . $label . '.';
            }
            return $lines;
        };
        $parishId = $id($input['parish_id'], 'parish');
        $venueId = $id($input['venue_id'], 'venue');
        $exdates = $dates($input['exdates_text'], 'exception dates');
        $rdates = $dates($input['rdates_text'], 'additional dates');
        try {
            $rrule = $this->rule(static fn (string $key): string => (string) $input[$key], true);
        } catch (InvalidArgumentException) {
            $rrule = null;
            $errors[] = 'Choose valid recurrence settings.';
        }
        $details = new EventDetails(
            $parishId,
            $venueId,
            $input['start_local'],
            $input['end_local'] === '' ? null : $input['end_local'],
            $input['all_day'] === '1',
            $rrule,
            $exdates,
            $rdates,
            $input['featured'] === '1',
            $input['status_flag'],
            $this->storedId($postId, 'source_candidate_id'),
            $contact
        );
        return [$details, $input, array_values(array_unique($errors))];
    }

    /**
     * Build event details from stored or REST meta, collecting a message for every value of the wrong shape.
     *
     * @param array<string, mixed> $meta
     * @param list<string> $errors
     */
    private function detailsFromMeta(int $postId, array $meta, array &$errors): EventDetails
    {
        $id = function (mixed $value, string $label) use (&$errors): ?int {
            if (in_array($value, [null, '', 0, '0'], true)) {
                return null;
            }
            if (! is_scalar($value) || ! is_numeric($value) || (int) $value < 1) {
                $errors[] = 'The saved ' . $label . ' ID is invalid.';
                return null;
            }
            return (int) $value;
        };
        $text = function (mixed $value, string $label) use (&$errors): string {
            if ($value !== null && ! is_scalar($value)) {
                $errors[] = 'The saved event ' . $label . ' must be text.';
                return '';
            }
            return trim((string) $value);
        };
        $boolean = function (mixed $value, string $label) use (&$errors): bool {
            if (! in_array($value, self::TRUE_VALUES, true) && ! in_array($value, self::FALSE_VALUES, true)) {
                $errors[] = 'The saved event ' . $label . ' must be true or false.';
            }
            return in_array($value, self::TRUE_VALUES, true);
        };
        $dates = function (mixed $value, string $kind) use (&$errors): array {
            if (! is_array($value)) {
                $errors[] = 'The saved ' . $kind . ' dates must be a list.';
                return [];
            }
            $dates = [];
            foreach ($value as $date) {
                if (is_string($date)) {
                    $dates[] = trim($date);
                } else {
                    $errors[] = 'Each saved ' . $kind . ' date must be text.';
                }
            }
            return $dates;
        };
        $parishId = $id($meta['parish_id'] ?? 0, 'parish');
        $venueId = $id($meta['venue_id'] ?? 0, 'venue');
        $start = $text($meta['start_local'] ?? '', 'start');
        $end = $text($meta['end_local'] ?? '', 'end');
        $allDay = $boolean($meta['all_day'] ?? false, 'all-day setting');
        $rrule = $text($meta['rrule'] ?? '', 'RRULE');
        $exdates = $dates($meta['exdates'] ?? [], 'exception');
        $rdates = $dates($meta['rdates'] ?? [], 'additional');
        $featured = $boolean($meta['featured'] ?? false, 'featured setting');
        $status = $text($meta['status_flag'] ?? 'scheduled', 'status');
        $sourceId = $id($meta['source_candidate_id'] ?? $this->storedId($postId, 'source_candidate_id') ?? 0, 'source candidate');
        $contact = ['name' => '', 'email' => '', 'phone' => ''];
        $storedContact = $meta['contact'] ?? ($postId > 0 ? get_post_meta($postId, 'contact', true) : []);
        if (is_array($storedContact)) {
            foreach (array_keys($contact) as $field) {
                if (isset($storedContact[$field]) && ! is_string($storedContact[$field])) {
                    $errors[] = 'The saved event contact details must be text.';
                } elseif (isset($storedContact[$field])) {
                    $contact[$field] = $storedContact[$field];
                }
            }
        } elseif ($storedContact !== null && $storedContact !== '') {
            $errors[] = 'The saved event contact details must be an object.';
        }

        return new EventDetails($parishId, $venueId, $start, $end === '' ? null : $end, $allDay, $rrule === '' ? null : $rrule,
            $exdates, $rdates, $featured, $status, $sourceId, $contact);
    }

    /** @return array<string, mixed> */
    private function storedMetaValues(int $postId): array
    {
        $values = [];
        foreach (self::STORED_META as $key) {
            $values[$key] = $postId > 0 ? get_post_meta($postId, $key, true) : null;
        }
        if ($values['status_flag'] === '' || $values['status_flag'] === null) {
            $values['status_flag'] = 'scheduled';
        }
        return $values;
    }

    /** @return array<string, mixed> the stored meta as the form's fields */
    private function savedFormValues(int $postId): array
    {
        $meta = $this->storedMetaValues($postId);
        $recurrence = $this->presetMapper->fromRRule(is_scalar($meta['rrule']) ? (string) $meta['rrule'] : null);
        $contact = is_array($meta['contact']) ? $meta['contact'] : [];
        $string = static fn (mixed $value, string $default = ''): string => is_scalar($value) ? (string) $value : $default;
        $id = static fn (mixed $value): string => is_scalar($value) && (int) $value > 0 ? (string) (int) $value : '';
        $flag = static fn (mixed $value): string => in_array($value, [true, 1, '1', 'on'], true) ? '1' : '';
        $lines = static fn (mixed $value): string => is_array($value)
            ? implode("\n", array_filter($value, static fn ($date): bool => is_string($date) && $date !== '')) : '';

        return [
            'parish_id' => $id($meta['parish_id']),
            'venue_id' => $id($meta['venue_id']),
            'start_local' => $string($meta['start_local']),
            'end_local' => $string($meta['end_local']),
            'all_day' => $flag($meta['all_day']),
            'recurrence_preset' => $recurrence['preset'],
            'weekday' => $recurrence['weekday'],
            'ordinal' => $recurrence['ordinal'],
            'month_day' => $recurrence['month_day'],
            'rrule_custom' => $recurrence['custom_rule'],
            'exdates_text' => $lines($meta['exdates']),
            'rdates_text' => $lines($meta['rdates']),
            'featured' => $flag($meta['featured']),
            'status_flag' => $string($meta['status_flag'], 'scheduled'),
            'contact' => [
                'name' => $string($contact['name'] ?? null),
                'email' => $string($contact['email'] ?? null),
                'phone' => $string($contact['phone'] ?? null),
            ],
        ];
    }

    /** @param array<string, mixed> $values validated values */
    private function persistMeta(int $postId, array $values): void
    {
        foreach (['parish_id', 'venue_id', 'start_local', 'end_local', 'all_day', 'rrule', 'exdates', 'rdates', 'featured', 'status_flag'] as $key) {
            if (in_array($key, ['parish_id', 'venue_id', 'end_local', 'rrule'], true) && ($values[$key] === null || $values[$key] === '')) {
                delete_post_meta($postId, $key);
            } else {
                update_post_meta($postId, $key, $values[$key]);
            }
        }
        $contact = [
            'name' => sanitize_text_field($values['contact']['name']),
            'email' => sanitize_email($values['contact']['email']),
            'phone' => sanitize_text_field($values['contact']['phone']),
        ];
        if (implode('', $contact) === '') {
            delete_post_meta($postId, 'contact');
        } else {
            update_post_meta($postId, 'contact', $contact);
        }
    }

    /**
     * @param list<string> $errors
     * @return list<string> input errors, then the validator's, then the directory checks
     */
    private function allErrors(array $errors, EventValidationResult $validation): array
    {
        $parishId = $validation->values['parish_id'];
        $venueId = $validation->values['venue_id'];
        $errors = array_merge($errors, $validation->errors);
        if ($parishId !== null && $this->parishes->findById($parishId) === null) {
            $errors[] = 'Choose an existing parish.';
        }
        if ($venueId !== null && $parishId === null) {
            $errors[] = 'Choose a parish before selecting a venue.';
        } elseif ($venueId !== null && $this->venues->findVenue($venueId)?->parishId !== $parishId) {
            $errors[] = 'Choose a venue that belongs to the selected parish.';
        }
        return array_values(array_unique($errors));
    }

    /** @param callable(string): string $value */
    private function rule(callable $value, bool $strict = false): ?string
    {
        try {
            return $this->presetMapper->toRRule($value('recurrence_preset'), $value('weekday'), $value('ordinal'), $value('month_day'), $value('rrule_custom'));
        } catch (InvalidArgumentException $failure) {
            if ($strict) {
                throw $failure;
            }
            return null;
        }
    }

    private function validationState(int $postId): array
    {
        $state = get_transient($this->validationKey($postId));
        return is_array($state) ? $state : [];
    }

    private function validationKey(int $postId): string
    {
        return 'adct_pi_event_validation_' . get_current_user_id() . '_' . $postId;
    }

    private function storedId(int $postId, string $key): ?int
    {
        $value = get_post_meta($postId, $key, true);
        return is_scalar($value) && is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return array<int, string> */
    private function parishNames(): array
    {
        if ($this->parishNames === null) {
            $this->parishNames = [];
            foreach ($this->parishes->findForEventEditor() as $parish) {
                $this->parishNames[(int) $parish['id']] = (string) $parish['name'];
            }
        }
        return $this->parishNames;
    }

    private function parishLabel(int $parishId): ?string
    {
        return $this->parishNames()[$parishId] ?? null;
    }

    private function query(string $key): string
    {
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
    }

    private function parseLocalDateTime(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        return $date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i') !== $value ? null : $date;
    }

    private static function row(string $label, ?string $for, string $field): void
    {
        echo '<tr><th scope="row">' . ($for === null ? $label : '<label for="' . $for . '">' . $label . '</label>') . '</th><td>' . $field . '</td></tr>';
    }

    /** @param array<string, string> $options */
    private static function select(string $id, ?string $field, array $options, string $current, ?string $name = null): string
    {
        $html = '<select id="' . esc_attr($id) . '" name="' . esc_attr($name ?? 'adct_event[' . $field . ']') . '">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . esc_attr((string) $value) . '"' . self::selected($current, (string) $value) . '>' . esc_html($label) . '</option>';
        }
        return $html . '</select>';
    }

    private static function selected(string $current, string $value): string
    {
        return $current === $value ? ' selected="selected"' : '';
    }

    private static function input(string $id, string $field, string $type, string $value): string
    {
        return '<input id="' . $id . '" name="adct_event[' . $field . ']" type="' . $type . '" value="' . esc_attr($value) . '" />';
    }

    private static function checkbox(string $field, string $value, string $label): string
    {
        return '<label><input name="adct_event[' . $field . ']" type="checkbox" value="1"' . ($value === '1' ? ' checked="checked"' : '') . ' /> ' . $label . '</label>';
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . esc_attr($value) . '" />';
    }
}
