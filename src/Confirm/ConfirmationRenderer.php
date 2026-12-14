<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Parsing\Stages\ConfidenceScoringStage;
use ADCT\ParishIntake\Core\Parsing\UnparsedDateTimeCandidate;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Renders the submitter's preview email (HTML and plain text) for one batch. */
final class ConfirmationRenderer
{
    public const SUBJECT = 'Please review your event preview — Archdiocese of Cape Town';

    private const NOT_IDENTIFIED = 'Not identified';
    private const INTRO = 'Highlighted details may be uncertain or missing. Where a detail is marked "not stated in the notice", the parser could not find it in your text and filled in a guess — please correct it. Confirm and Deny links now open a review page; the Edit link is not active yet.';
    private const APPROVAL = 'Every new event still needs approval by a dean or an Archdiocese reviewer.';
    private const REPLY = 'To change the date, time or place, reply to this email with the corrected details, always including the date, for example "Date: 14/03/2027", "Time: 18:00" and "Venue: Parish hall". We will send you an updated preview to confirm.';
    private const CONTACT = 'For anything else, contact events@adct.org.za.';
    private const WHY = 'You received this because an event notice was sent to events@adct.org.za with this address as the sender or a trusted Reply-To.';
    private const TABLE = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"';

    private DateTimeZone $timezone;
    private float $fieldThreshold;

    /** @param ?float $fieldThreshold a field scoring below this is highlighted; defaults to the pipeline's own */
    public function __construct(?DateTimeZone $timezone = null, ?float $fieldThreshold = null)
    {
        $this->timezone = $timezone ?? new DateTimeZone('Africa/Johannesburg');
        $this->fieldThreshold = $fieldThreshold !== null && is_finite($fieldThreshold)
            ? max(0.0, min(1.0, $fieldThreshold))
            : ConfidenceScoringStage::DEFAULT_FIELD_THRESHOLD;
    }

    /**
     * @param array<int, array{approve: string, deny: string, edit: string}> $links per candidate ID
     * @param ?string $confirmAll null leaves the Confirm all link out (the email shows only some of the drafts)
     * @param string $notice plain text shown first (a reminder, or what a reply changed); never markup
     * @return array{subject: string, html: string, text: string}
     */
    public function render(ConfirmationBatch $batch, array $links, ?string $confirmAll, string $notice = '', string $subject = self::SUBJECT): array
    {
        if ($batch->candidates === []) {
            throw new InvalidArgumentException('A confirmation preview email needs at least one candidate.');
        }
        $count = count($batch->candidates);
        $found = sprintf('We found %d %s in your notice. Please check each preview below.', $count, $count === 1 ? 'event' : 'events');
        $html = [
            '<!doctype html>',
            '<html lang="en">',
            '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>',
            '<body style="margin:0;padding:0;background-color:#f4f5f7;color:#263238;font-family:Arial,Helvetica,sans-serif;">',
            self::TABLE . ' style="border-collapse:collapse;background-color:#f4f5f7;">',
            '<tr><td align="center" style="padding:24px 12px;">',
            self::TABLE . ' style="width:100%;max-width:640px;border-collapse:collapse;background-color:#ffffff;">',
            '<tr><td style="padding:28px 24px 12px;">',
            '<h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;color:#17324d;">Please review your event preview</h1>',
            ...($notice === '' ? [] : ['<p style="margin:0 0 16px;padding:12px 14px;border-left:4px solid #385b78;background-color:#edf3f8;font-size:15px;line-height:1.5;">'
                . $this->escape($notice) . '</p>']),
            '<p style="margin:0 0 16px;font-size:16px;line-height:1.5;">' . $found . '</p>',
            '<p style="margin:0 0 20px;padding:12px 14px;border-left:4px solid #d99a00;background-color:#fff4d6;font-size:14px;line-height:1.5;">'
                . $this->escape(self::INTRO) . ' ' . self::APPROVAL . '</p>',
            '</td></tr>',
        ];
        $text = ['Please review your event preview', '', ...($notice === '' ? [] : [$notice, '']), $found, self::INTRO, self::APPROVAL, ''];

        foreach ($batch->candidates as $index => $candidate) {
            $link = $links[$candidate->id] ?? throw new InvalidArgumentException('A confirmation preview candidate has no action links.');
            $card = $this->card($candidate);
            $title = 'Event ' . ($index + 1) . ': ';
            $html[] = '<tr><td style="padding:0 24px 20px;">';
            $html[] = self::TABLE . ' style="border:1px solid #d7dee5;border-collapse:collapse;">';
            $html[] = '<tr><td style="padding:16px 18px;background-color:' . ($card['titleUncertain'] ? '#fff4d6' : '#edf3f8') . ';">';
            $html[] = '<h2 style="margin:0;font-size:19px;line-height:1.35;color:#17324d;">' . $title . $this->escape($card['title'])
                . match (true) {
                    $card['titleFabricated'] => ' <span style="font-size:13px;font-weight:normal;color:#7a3030;">Not stated in the notice — please check</span>',
                    $card['titleAi'] => ' <span style="font-size:13px;font-weight:normal;color:#704f00;">Filled in by AI — please check</span>',
                    $card['titleUncertain'] => ' <span style="font-size:13px;font-weight:normal;color:#704f00;">Please check</span>',
                    default => '',
                }
                . '</h2></td></tr>';
            $html[] = '<tr><td style="padding:16px 18px 4px;">';
            if ($candidate->matchTitle !== null && in_array($candidate->matchKind, ['update', 'cancellation', 'postponement'], true)) {
                $label = ['cancellation' => 'This will cancel: ', 'postponement' => 'This will postpone: '][$candidate->matchKind] ?? 'This will update: ';
                $html[] = '<p style="padding:10px;background-color:#fff4d6;">' . $this->escape($label . $candidate->matchTitle) . '</p>';
                $text[] = $label . $candidate->matchTitle;
            }
            $text[] = $title . $card['title'] . match (true) {
                $card['titleAi'] => ' (filled in by AI, please check)',
                $card['titleUncertain'] => ' (please check)',
                default => '',
            };
            foreach ($card['rows'] as [$label, $value, $uncertain, $fabricated, $ai]) {
                $html[] = $this->htmlRow($label, $value, $uncertain, $fabricated, $ai);
                $text[] = $label . ': ' . $value . match (true) {
                    $fabricated => ' (not stated in the notice — the parser guessed this, please correct it)',
                    $ai => ' (filled in by AI from your message, please check)',
                    $uncertain => ' (please check)',
                    default => '',
                };
            }
            $html[] = $this->htmlRow('Review notes', $card['notes'], $candidate->notes !== [], false);
            $html[] = '</td></tr>';
            $confidence = 'Parser confidence: ' . number_format($candidate->confidence * 100, 0) . '%';
            $html[] = '<tr><td style="padding:8px 18px 16px;font-size:13px;line-height:1.5;color:#596773;">' . $confidence
                . ($candidate->confidence < ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD ? ' — please review all details carefully.' : '')
                . '</td></tr>';
            $html[] = '<tr><td style="padding:0 18px 18px;">';
            $html[] = $this->button($link['approve'], 'Confirm', '#285d3c');
            $html[] = $this->button($link['deny'], 'Deny', '#7a3030');
            $html[] = $this->button($link['edit'], 'Edit (not active)', '#385b78');
            $html[] = '</td></tr>';
            $html[] = '</table></td></tr>';
            array_push(
                $text,
                'Review notes: ' . $card['notes'],
                $confidence,
                'Confirm: ' . $link['approve'],
                'Deny: ' . $link['deny'],
                'Edit (not active): ' . $link['edit'],
                ''
            );
        }

        $mailto = '<a href="mailto:events@adct.org.za" style="color:#17324d;">events@adct.org.za</a>';
        $html[] = '<tr><td style="padding:0 24px 24px;">'
            . ($confirmAll === null ? '' : '<p style="margin:0 0 12px;font-size:14px;line-height:1.5;">'
            . '<a href="' . $this->escape($confirmAll) . '" '
            . 'style="display:inline-block;padding:12px 18px;background-color:#285d3c;color:#ffffff;text-decoration:none;font-weight:bold;">'
            . 'Confirm all</a></p>')
            . '<p style="margin:0 0 12px;font-size:14px;line-height:1.5;">' . $this->escape(self::REPLY) . '</p>'
            . '<p style="margin:0;font-size:14px;line-height:1.5;">For anything else, contact ' . $mailto . '.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:18px 24px;background-color:#edf3f8;font-size:12px;line-height:1.5;color:#46525c;">'
            . '<p style="margin:0 0 8px;">' . self::WHY . '</p>'
            . '<p style="margin:0;">Archdiocese of Cape Town · ' . $mailto . '</p>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
        array_push($text, ...($confirmAll === null ? [] : ['Confirm all: ' . $confirmAll, '']));
        array_push($text, self::REPLY, self::CONTACT, '', self::WHY, 'Archdiocese of Cape Town · events@adct.org.za');

        return ['subject' => $subject, 'html' => implode("\n", $html), 'text' => implode("\n", $text)];
    }

    /**
     * The values shown for one candidate, and which the submitter should check. A field the scorer marked
     * "unsupported" was invented, not read (#130), and is labelled as a guess; an unreadable date or time
     * phrase (#167) marks its row and is spelled out in the notes.
     *
     * ADR 0032: a field the AI filled in is marked as such and asked to be checked.
     *
     * @return array{title: string, titleUncertain: bool, titleFabricated: bool, titleAi: bool, notes: string, rows: list<array{string, string, bool, bool, bool}>}
     */
    private function card(ConfirmationCandidate $candidate): array
    {
        $fields = $candidate->fields;
        $recurrence = $candidate->recurrence;
        $scores = $candidate->fieldScores();
        $notes = implode(' ', $candidate->notes);
        // A weak overall score only marks every field when there is no per-field evidence to go on.
        $noEvidence = $candidate->confidence < ReviewQueuePolicy::DEFAULT_CONFIDENCE_THRESHOLD && $scores === [];
        $weak = fn (string $field): bool => isset($scores[$field]) && $scores[$field]['score'] < $this->fieldThreshold;
        $unparsed = UnparsedDateTimeCandidate::fromNotes($candidate->notes);
        $allDay = ($fields['all_day'] ?? false) === true
            || in_array(strtolower((string) ($fields['all_day'] ?? '')), ['1', 'yes', 'true'], true);
        $location = [];
        foreach (['venue', 'venue_text', 'venue_address', 'venue_suburb'] as $field) {
            $value = $this->display($fields[$field] ?? null, 512);
            if ($value !== self::NOT_IDENTIFIED && ! in_array($value, $location, true)) {
                $location[] = $value;
            }
        }
        $spec = [
            ['Date', 'event_date', $this->dateRange($fields['event_date'] ?? null, $fields['event_end_date'] ?? null),
                $unparsed->hasDate() || $this->containsAny($notes, ['weekday does not match', 'ambiguous', 'verify the date'])
                || (bool) ($recurrence['anchor_inferred'] ?? false)],
            ['Time', 'event_time', $this->timeRange($fields['event_time'] ?? null, $fields['event_end_time'] ?? null, $allDay),
                $unparsed->hasTime() || $this->containsAny($notes, ['end time', 'verify the time'])],
            ['Location', 'venue', $location === [] ? self::NOT_IDENTIFIED : implode(', ', $location), false],
            ['Parish', 'parish_name', $this->display($fields['parish_name'] ?? null, 512), false],
            ['Description', 'description', $this->display($fields['description'] ?? null, 4000), false],
            ['Event type', 'event_type', $this->display($fields['event_type'] ?? null, 512), false],
            ['Contact', 'contact', $this->display($fields['contact'] ?? null, 1000), false],
            ['Recurrence', 'recurrence', $this->recurrenceLabel($recurrence),
                $this->containsAny($notes, ['recurrence', 'repeats', 'schedule']) || (bool) ($recurrence['ambiguous'] ?? false)],
        ];
        $ai = AiFilledFields::of($fields);
        $rows = [];
        foreach ($spec as [$label, $key, $value, $extra]) {
            $rows[] = [
                $label,
                $value,
                $value === self::NOT_IDENTIFIED || $weak($key) || $extra || in_array($key, $ai, true)
                    || ($noEvidence && ($key !== 'recurrence' || $recurrence !== [])),
                ($scores[$key]['origin'] ?? null) === 'unsupported',
                in_array($key, $ai, true),
            ];
        }
        $title = $this->display($fields['title'] ?? null, 512);
        $readable = array_map(
            static fn (string $note): string => UnparsedDateTimeCandidate::describe($note) ?? $note,
            $candidate->notes
        );

        return [
            'title' => $title === self::NOT_IDENTIFIED ? 'Title not identified — please check' : $title,
            'titleUncertain' => $title === self::NOT_IDENTIFIED || $weak('title') || $noEvidence || in_array('title', $ai, true),
            'titleFabricated' => ($scores['title']['origin'] ?? null) === 'unsupported',
            'titleAi' => in_array('title', $ai, true),
            'notes' => $candidate->notes === [] ? 'No extraction notes.' : $this->display(implode(' ', $readable), 2000),
            'rows' => $rows,
        ];
    }

    private function dateRange(mixed $start, mixed $end): string
    {
        $startDate = $this->date($start);
        $endDate = $this->date($end);
        if ($startDate === null) {
            return self::NOT_IDENTIFIED;
        }

        return $endDate === null || $endDate === $startDate ? $startDate : $startDate . ' to ' . $endDate;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 64 || trim($value) === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== trim($value)
        ) {
            return null;
        }

        return $date->format('j F Y');
    }

    private function timeRange(mixed $start, mixed $end, bool $allDay): string
    {
        if ($allDay) {
            return 'All day';
        }
        $startTime = $this->time($start);
        $endTime = $this->time($end);
        if ($startTime === null) {
            return self::NOT_IDENTIFIED;
        }

        return $endTime === null ? $startTime : $startTime . ' to ' . $endTime;
    }

    private function time(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 32 || preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D', trim($value)) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!H:i', trim($value), $this->timezone);

        return $date === false ? null : $date->format('g:i a');
    }

    /** @param array<string, mixed> $recurrence */
    private function recurrenceLabel(array $recurrence): string
    {
        $phrase = $this->display($recurrence['text'] ?? null, 512);
        if ($phrase !== self::NOT_IDENTIFIED) {
            return 'Repeats: ' . $phrase;
        }
        $frequency = $recurrence['frequency'] ?? $recurrence['freq'] ?? $recurrence['type'] ?? null;
        if (is_string($frequency) && trim($frequency) !== '' && strtolower($frequency) !== 'none') {
            $interval = $recurrence['interval'] ?? null;

            return 'Repeats ' . strtolower($frequency)
                . (is_numeric($interval) && (int) $interval > 1 ? ' every ' . (int) $interval . ' intervals' : '');
        }

        return ($recurrence['is_recurring'] ?? false) === true || $recurrence !== []
            ? 'Recurring schedule — please check'
            : 'One-time event';
    }

    /** Control characters blanked, trimmed, and cut at a UTF-8 boundary with an ellipsis. */
    private function display(mixed $value, int $maximumBytes): string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return self::NOT_IDENTIFIED;
        }
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', (string) $value) ?? (string) $value);
        if ($value === '') {
            return self::NOT_IDENTIFIED;
        }
        if (strlen($value) <= $maximumBytes) {
            return $value;
        }
        $value = substr($value, 0, $maximumBytes);
        while ($value !== '' && preg_match('//u', $value) !== 1) {
            $value = substr($value, 0, -1);
        }

        return rtrim($value) . '…';
    }

    /** @param list<string> $needles */
    private function containsAny(string $value, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (stripos($value, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private function htmlRow(string $label, string $value, bool $uncertain, bool $fabricated, bool $ai = false): string
    {
        $background = $fabricated ? '#fdecec' : ($uncertain ? '#fff4d6' : '#ffffff');
        $labelColor = $fabricated ? '#7a3030' : ($uncertain ? '#704f00' : '#46525c');
        $marker = $fabricated
            ? ' <span aria-label="not stated in the notice — please check">*</span>'
            : ($uncertain ? ' <span aria-label="please check">*</span>' : '');
        $note = match (true) {
            $fabricated => '<br><span style="font-size:13px;line-height:1.45;color:#7a3030;">'
                . 'Not stated in the notice — the parser guessed this, please correct it.</span>',
            $ai => '<br><span style="font-size:13px;line-height:1.45;color:#704f00;">'
                . 'Filled in by AI from your message — please check it.</span>',
            default => '',
        };

        return self::TABLE . ' style="border-collapse:collapse;background-color:' . $background . ';">'
            . '<tr><td width="115" valign="top" style="width:115px;padding:8px 8px 8px 0;font-size:14px;line-height:1.45;font-weight:bold;color:'
            . $labelColor . ';">' . $this->escape($label) . $marker
            . '</td><td valign="top" style="padding:8px 0;font-size:14px;line-height:1.45;color:#263238;">'
            . nl2br($this->escape($value), false) . $note
            . '</td></tr></table>';
    }

    private function button(string $url, string $label, string $color): string
    {
        return '<a href="' . $this->escape($url) . '" style="display:inline-block;margin:0 8px 8px 0;'
            . 'padding:10px 14px;background-color:' . $color
            . ';color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;">'
            . $this->escape($label) . '</a>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
