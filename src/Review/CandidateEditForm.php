<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Review\Portal\PosterUpload;

/**
 * The candidate edit form, shared by the reviewer's detail screen and the dean's front-end editor.
 * It posts to admin-post.php; dates are day-first; every control name is a key CandidateEditValidator reads.
 */
final class CandidateEditForm
{
    /** The page a front-end form belongs to, kept when the form is shown again on admin-post.php after an error. */
    public const RETURN_FIELD = 'adct_pi_return';

    /** @var list<string> rows marked as filled in by AI during the current render */
    private array $aiRows = [];

    /** @var array<string, string> the presets RRulePresetMapper accepts; `custom` takes a raw rule */
    private const PRESETS = [
        'none' => 'Does not repeat',
        'weekly' => 'Weekly on a weekday',
        'monthly_ordinal' => 'Monthly on an ordinal weekday',
        'monthly_day' => 'Monthly on a day of the month',
        'custom' => 'Custom rule (RRULE)',
    ];

    /** @var array<string, string> */
    private const WEEKDAYS = [
        'MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday',
        'FR' => 'Friday', 'SA' => 'Saturday', 'SU' => 'Sunday',
    ];

    /** @var array<string, string> */
    private const ORDINALS = ['1' => 'first', '2' => 'second', '3' => 'third', '4' => 'fourth', '-1' => 'last'];

    /** @var array<string, string> */
    private const STATUS_FLAGS = ['scheduled' => 'Scheduled', 'cancelled' => 'Cancelled', 'postponed' => 'Postponed'];

    /** @var array<string, array{string, string, string}> name => label, attributes, help */
    private const TEXT_ROWS = [
        'title' => ['Event title', 'maxlength="200" required', ''],
        'event_date' => ['Date', 'inputmode="numeric" placeholder="12/10/2026" size="12"', 'Day first, for example 12/10/2026.'],
        'event_time' => ['Start time', 'inputmode="numeric" placeholder="18:00" size="6"', ''],
        'event_end_date' => ['End date', 'inputmode="numeric" placeholder="14/10/2026" size="12"',
            'Optional. An end time without an end date means the event ends on the start date.'],
        'event_end_time' => ['End time', 'inputmode="numeric" placeholder="20:00" size="6"', ''],
    ];

    /** @var array<string, array{string, string, string}> name => label, type, attributes */
    private const CONTACT_ROWS = [
        'contact_name' => ['Contact name', 'text', 'maxlength="100"'],
        'contact_email' => ['Contact email', 'email', 'maxlength="191"'],
        'contact_phone' => ['Contact phone', 'text', 'maxlength="40"'],
    ];

    /**
     * @param array<string, mixed> $inputs current values, from CandidateFieldSet::toInputs()
     * @param array<string, string> $errors field name => message
     * @param list<array<string, mixed>> $parishes the parishes this person may choose
     * @param array<string, string|int> $hidden hidden fields, `action` included
     * @param string|null $unparsedDateSentence #167: asked as an acknowledgement on an approvable row
     * @param string|null $submitOnly ADR 0028 portal: one submit button with this label; no featured, status or decision controls
     * @param string|null $posterHelp ADR 0037 portal: offers a poster file under this help text; null offers none
     * @param list<string> $aiFields ADR 0032: field keys the AI filled in, marked on their rows
     */
    public function render(
        array $inputs,
        array $errors,
        array $parishes,
        array $hidden,
        string $nonceAction,
        string $nonceName,
        bool $editable,
        bool $canApprove,
        ?string $unparsedDateSentence = null,
        string $rejectLabel = 'Reject',
        ?string $submitOnly = null,
        array $aiFields = [],
        ?string $posterHelp = null
    ): void {
        // The AI's venue is text; the form chooses a directory venue, so that row carries the mark.
        $this->aiRows = str_replace('venue', 'venue_id', $aiFields);
        $portal = $submitOnly !== null;
        $readonly = $editable ? '' : 'readonly';
        $disabled = $editable ? '' : 'disabled';
        $contact = is_array($inputs['contact'] ?? null) ? $inputs['contact'] : [];
        ?>
        <h2>Event details</h2>
        <?php if (! $editable) : ?>
            <div class="notice notice-info inline"><p>This candidate has already been decided, so its details are read-only.</p></div>
        <?php elseif ($errors !== []) : ?>
            <div class="notice notice-error inline"><p>The form could not be saved. Fix the highlighted fields and try again.</p></div>
        <?php else : ?>
            <p class="description">Dates are day-first: 12/10/2026 is 12 October 2026. Leave a time blank for an all-day event, or tick the box to drop the times deliberately.</p>
        <?php endif; ?>
        <?php if ($aiFields !== []) : ?>
            <div class="notice notice-warning inline adct-pi-ai-filled"><p><?php echo esc_html((string) AiFilledFields::sentenceFor($aiFields)); ?> A value you change here is no longer marked.</p></div>
        <?php endif; ?>
        <?php // With a file, the action is in the URL too: PHP drops every posted field when the request is over its size limit. ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php') . ($posterHelp === null ? '' : '?action=' . rawurlencode((string) ($hidden['action'] ?? '')))); ?>" class="adct-pi-edit-form"<?php echo $posterHelp === null ? '' : ' enctype="multipart/form-data"'; ?>>
            <?php foreach ($hidden as $name => $value) : ?>
                <input type="hidden" name="<?php echo esc_attr((string) $name); ?>" value="<?php echo esc_attr((string) $value); ?>" />
            <?php endforeach; ?>
            <?php wp_nonce_field($nonceAction, $nonceName); ?>
            <table class="form-table" role="presentation"><tbody>
                <?php foreach (self::TEXT_ROWS as $name => [$label, $attributes, $help]) : ?>
                    <?php $this->openRow($name, $label, $errors); ?>
                        <input type="text" name="<?php echo esc_attr($name); ?>" id="adct-pi-field-<?php echo esc_attr($name); ?>"
                            value="<?php echo esc_attr(self::str($inputs, $name)); ?>" <?php echo $attributes . ' ' . $readonly . ' ' . self::invalid($name, $errors); ?> />
                        <?php $this->closeRow($name, $errors, $help); ?>
                    <?php if ($name === 'event_date') : ?>
                        <?php $this->openRow('all_day', 'All day'); ?>
                            <label><input type="checkbox" name="all_day" id="adct-pi-field-all_day" value="1" <?php echo $disabled . ' ' . self::checked($inputs, 'all_day'); ?> /> All-day event (no start or end time)</label>
                        <?php $this->closeRow('all_day', []); ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php $this->openRow('parish_id', 'Parish', $errors); ?>
                    <select name="parish_id" id="adct-pi-field-parish_id" <?php echo $disabled; ?>>
                        <?php $this->parishOptions($parishes, self::str($inputs, 'parish_id')); ?>
                    </select>
                <?php $this->closeRow('parish_id', $errors); ?>
                <?php $this->openRow('venue_id', 'Venue', $errors); ?>
                    <input type="number" name="venue_id" id="adct-pi-field-venue_id" min="1" class="small-text"
                        value="<?php echo esc_attr(self::str($inputs, 'venue_id')); ?>" <?php echo $disabled; ?> />
                <?php $this->closeRow('venue_id', $errors, 'A venue belonging to the parish above. Leave it blank to use the venue named in the description.'); ?>
                <?php $this->openRow('event_type', 'Event type', $errors); ?>
                    <input type="text" name="event_type" id="adct-pi-field-event_type" value="<?php echo esc_attr(self::str($inputs, 'event_type')); ?>"
                        maxlength="50" <?php echo $readonly . ' ' . self::invalid('event_type', $errors); ?> />
                <?php $this->closeRow('event_type', $errors); ?>
                <?php $this->textarea('description', 'Description', self::str($inputs, 'description'), 5, 60, $errors, $readonly); ?>
                <?php if ($posterHelp !== null) : ?>
                    <?php $this->openRow(PosterUpload::FIELD, __('Poster', 'adct-parish-intake'), $errors); ?>
                        <input type="file" name="<?php echo esc_attr(PosterUpload::FIELD); ?>" id="adct-pi-field-<?php echo esc_attr(PosterUpload::FIELD); ?>"
                            accept="<?php echo esc_attr(PosterUpload::ACCEPT); ?>" <?php echo self::invalid(PosterUpload::FIELD, $errors); ?> />
                    <?php $this->closeRow(PosterUpload::FIELD, $errors, $posterHelp); ?>
                <?php endif; ?>
                <?php foreach (self::CONTACT_ROWS as $name => [$label, $type, $attributes]) : ?>
                    <?php $this->openRow($name, $label, $errors); ?>
                        <input type="<?php echo esc_attr($type); ?>" name="<?php echo esc_attr($name); ?>" id="adct-pi-field-<?php echo esc_attr($name); ?>"
                            value="<?php echo esc_attr(CandidateFieldSet::stringValue($contact[substr($name, 8)] ?? '')); ?>" <?php echo $attributes . ' ' . $readonly; ?> />
                    <?php $this->closeRow($name, $errors); ?>
                <?php endforeach; ?>
                <?php if (! $portal) : ?>
                    <?php $this->openRow('featured', 'Featured'); ?>
                        <label><input type="checkbox" name="featured" id="adct-pi-field-featured" value="1" <?php echo $disabled . ' ' . self::checked($inputs, 'featured'); ?> /> Show this event prominently</label>
                    <?php $this->closeRow('featured', []); ?>
                    <?php $this->select('status_flag', 'Status', self::STATUS_FLAGS, self::str($inputs, 'status_flag', 'scheduled'), $disabled); ?>
                <?php endif; ?>
                <?php $this->recurrenceRows($inputs, $errors, $readonly, $disabled); ?>
                <?php $this->textarea('exdates', 'Excluded dates', implode("\n", CandidateFieldSet::stringList($inputs['exdates'] ?? [])), 3, 30, $errors, $readonly, 'One day-first date per line, for example 12/10/2026.'); ?>
                <?php $this->textarea('rdates', 'Extra dates', implode("\n", CandidateFieldSet::stringList($inputs['rdates'] ?? [])), 3, 30, $errors, $readonly, 'One day-first date per line, for a series that adds to its pattern.'); ?>
                <?php if (! $portal) : ?>
                    <?php $this->openRow('reason', 'Reason (rejection only)'); ?>
                        <input type="text" name="reason" id="adct-pi-field-reason" maxlength="500" />
                    <?php $this->closeRow('reason', [], 'Recorded on the candidate and in the audit log when you reject.'); ?>
                <?php endif; ?>
            </tbody></table>
            <?php if ($editable && $canApprove) : // #167: inside the form, or the box submits nothing ?>
                <?php $this->renderUnparsedDateAcknowledgement($unparsedDateSentence); ?>
            <?php endif; ?>
            <?php if ($editable && $portal) : ?>
                <p class="submit"><button type="submit" class="button button-primary"><?php echo esc_html($submitOnly); ?></button></p>
            <?php elseif ($editable) : ?>
                <p class="submit">
                    <button type="submit" class="button button-primary" name="save_mode" value="save">Save changes</button>
                    <?php if ($canApprove) : ?>
                        <button type="submit" class="button button-primary" name="save_mode" value="approve">Save and approve</button>
                    <?php endif; ?>
                    <button type="submit" class="button" name="save_mode" value="reject"><?php echo esc_html($rejectLabel); ?></button>
                </p>
            <?php endif; ?>
        </form>
        <?php
    }

    /** A path on this site, never another host. */
    public static function isLocalPath(string $url): bool
    {
        return preg_match('#\A/(?![/\\\\])[^\s\\\\]*\z#', $url) === 1;
    }

    /** #167: asked afresh on every approval of a row whose date could not be read; never pre-ticked. */
    public function renderUnparsedDateAcknowledgement(?string $sentence): void
    {
        if ($sentence === null || $sentence === '') {
            return;
        }
        ?>
        <div class="notice notice-warning inline">
            <p><?php echo esc_html($sentence); ?></p>
            <p><label><input type="checkbox" name="<?php echo esc_attr(CandidateReview::UNPARSED_DATE_FIELD); ?>" value="1" />
                I have read this and am approving the event without a date the notice stated clearly.</label></p>
            <p class="description">Or enter the correct date above and press Save and approve; that answers this as well.</p>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<string, string> $errors
     */
    private function recurrenceRows(array $inputs, array $errors, string $readonly, string $disabled): void
    {
        $preset = self::str($inputs, 'recurrence_preset', 'none');
        $this->select('recurrence_preset', 'Repeats', self::PRESETS, $preset, $disabled);
        $this->select('recurrence_weekday', 'Repeats on', ['' => 'Not specified'] + self::WEEKDAYS, self::str($inputs, 'recurrence_weekday'), $disabled);
        $this->select('recurrence_ordinal', 'Monthly on', ['' => 'Not specified'] + self::ORDINALS, self::str($inputs, 'recurrence_ordinal'), $disabled);
        $this->openRow('recurrence_month_day', 'Monthly on day');
        ?>
            <input type="number" name="recurrence_month_day" id="adct-pi-field-recurrence_month_day" min="1" max="31" class="small-text"
                value="<?php echo esc_attr(self::str($inputs, 'recurrence_month_day')); ?>" <?php echo $disabled; ?> />
        <?php
        $this->closeRow('recurrence_month_day', []);
        $this->textarea('recurrence_custom', 'Custom rule', self::str($inputs, 'recurrence_custom'), 3, 60, $errors, $readonly,
            'Full RRULE, for example FREQ=WEEKLY;BYDAY=TH. Only needed for a pattern the options above cannot express.'
            . ($preset !== 'custom' ? ' Ignored unless you choose "Custom rule (RRULE)" above.' : ''));
    }

    /** @param array<string, string> $errors */
    private function openRow(string $name, string $label, array $errors = []): void
    {
        $hasError = isset($errors[$name]);
        $ai = in_array($name, $this->aiRows, true);
        printf(
            '<tr class="%s"><th scope="row"><label for="adct-pi-field-%s">%s%s%s</label></th><td>',
            trim(($hasError ? 'adct-pi-row-error' : '') . ($ai ? ' adct-pi-row-ai' : '')),
            esc_attr($name),
            esc_html($label),
            $hasError ? ' <span class="required">*</span>' : '',
            $ai ? ' <span class="adct-pi-ai-badge">(filled in by AI)</span>' : ''
        );
    }

    /** @param array<string, string> $errors */
    private function closeRow(string $name, array $errors, string $help = ''): void
    {
        $error = $errors[$name] ?? null;
        if (is_string($error) && $error !== '') {
            printf('<span class="adct-pi-field-error-text">%s</span>', esc_html($error));
        }
        if ($help !== '') {
            printf('<p class="description">%s</p>', esc_html($help));
        }
        echo '</td></tr>';
    }

    /** @param array<string, string> $errors */
    private function textarea(string $name, string $label, string $value, int $rows, int $cols, array $errors, string $readonly, string $help = ''): void
    {
        $this->openRow($name, $label, $errors);
        printf(
            '<textarea name="%1$s" id="adct-pi-field-%1$s" rows="%2$d" cols="%3$d" %4$s %5$s>%6$s</textarea>',
            esc_attr($name),
            $rows,
            $cols,
            $readonly,
            self::invalid($name, $errors),
            esc_textarea($value)
        );
        $this->closeRow($name, $errors, $help);
    }

    /** @param array<string, string> $choices */
    private function select(string $name, string $label, array $choices, string $selected, string $disabled): void
    {
        $this->openRow($name, $label);
        printf('<select name="%1$s" id="adct-pi-field-%1$s" %2$s>', esc_attr($name), $disabled);
        foreach ($choices as $value => $text) {
            self::option((string) $value, (string) $text, (string) $value === $selected);
        }
        echo '</select>';
        $this->closeRow($name, []);
    }

    /** @param list<array<string, mixed>> $parishes an inactive stored parish stays selected so a save cannot move it */
    private function parishOptions(array $parishes, string $selected): void
    {
        self::option('', 'Not assigned', false);
        $offered = [];
        foreach ($parishes as $parish) {
            $id = (string) (int) ($parish['id'] ?? 0);
            $offered[$id] = true;
            self::option($id, (string) ($parish['name'] ?? ''), $id === $selected);
        }
        if ($selected !== '' && ! isset($offered[$selected])) {
            self::option($selected, 'Parish ' . $selected . ' (not active)', true);
        }
    }

    private static function option(string $value, string $label, bool $selected): void
    {
        printf('<option value="%s"%s>%s</option>', esc_attr($value), $selected ? ' selected' : '', esc_html($label));
    }

    /** @param array<string, string> $errors */
    private static function invalid(string $name, array $errors): string
    {
        return isset($errors[$name]) ? 'class="adct-pi-field-error" aria-invalid="true"' : '';
    }

    /** @param array<string, mixed> $inputs */
    private static function checked(array $inputs, string $name): string
    {
        return ($inputs[$name] ?? false) ? 'checked' : '';
    }

    /** @param array<string, mixed> $inputs */
    private static function str(array $inputs, string $key, string $default = ''): string
    {
        $value = $inputs[$key] ?? null;
        if (is_bool($value)) {
            return $value ? '1' : $default;
        }
        $text = CandidateFieldSet::stringValue($value);

        return $text === '' ? $default : $text;
    }
}
