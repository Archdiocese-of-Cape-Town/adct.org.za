<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Parsing\UnparsedDateTimeCandidate;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\CandidateEditResult;
use ADCT\ParishIntake\Core\Review\CandidateEditValidator;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use DomainException;
use Throwable;

/**
 * What the reviewer's wp-admin screen and the dean's front-end queue share: who is acting, which rows
 * may be edited or approved, the #167 acknowledgement, and the bulk and save-then-decide flows. Every
 * write goes through the repository, which re-applies the caller's scope inside its transaction.
 */
final class CandidateReview
{
    /** #167: posted when the approver has read that the notice's date could not be read. */
    public const UNPARSED_DATE_FIELD = 'adct_pi_unparsed_date_acknowledged';

    public const MAX_BULK = 25;

    private const TEXT_KEYS = [
        'title', 'event_date', 'event_time', 'event_end_date', 'event_end_time', 'event_type', 'description',
        'exdates', 'rdates', 'contact_name', 'contact_email', 'contact_phone', 'recurrence_custom',
    ];

    private const CHOICE_KEYS = [
        'all_day', 'featured', 'parish_id', 'venue_id', 'status_flag', 'recurrence_preset',
        'recurrence_weekday', 'recurrence_ordinal', 'recurrence_month_day',
    ];

    public function __construct(
        public readonly ReviewQueueRepository $queue,
        private readonly CandidatePublisher $publisher,
        public readonly ReviewQueuePolicy $policy = new ReviewQueuePolicy(),
        private readonly CandidateEditValidator $validator = new CandidateEditValidator(),
    ) {
    }

    /** Ends the request with $status, as WordPress does. */
    public static function fail(string $message, int $status): never
    {
        wp_die(esc_html($message), '', ['response' => $status]);
    }

    /**
     * The acting reviewer or dean, as [user id, email, holds REVIEW]; refuses anyone else and suspended accounts.
     *
     * @return array{int, string, bool}
     */
    public static function identity(string $queueName): array
    {
        $reviewer = current_user_can(Capabilities::REVIEW);
        if (! $reviewer && ! current_user_can(Capabilities::APPROVE_DEANERY)) {
            self::fail('You cannot view the ' . $queueName . '.', 403);
        }
        $user = wp_get_current_user();
        if (! self::isActive($user)) {
            self::fail('A current active account is required.', 403);
        }

        return [(int) $user->ID, (string) $user->user_email, $reviewer];
    }

    public static function isActive(mixed $user): bool
    {
        return $user instanceof \WP_User && (int) $user->ID >= 1 && (int) $user->user_status === 0;
    }

    /** @return array<string, mixed>|null the candidate, only when it is in this caller's scope */
    public function scoped(int $id, int $userId, string $email, bool $reviewer): ?array
    {
        return $reviewer
            ? $this->queue->findScopedForReviewer($id, $userId, $email)
            : $this->queue->findScoped($id, $userId, $email, false);
    }

    /**
     * The editor's POST input, sanitised; only keys the validator reads.
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function readEditForm(array $source): array
    {
        $form = [];
        foreach (self::TEXT_KEYS as $key) {
            if (isset($source[$key]) && is_string($source[$key])) {
                $form[$key] = sanitize_textarea_field(wp_unslash($source[$key]));
            }
        }
        foreach (self::CHOICE_KEYS as $key) {
            if (isset($source[$key]) && is_scalar($source[$key])) {
                $form[$key] = sanitize_text_field(wp_unslash((string) $source[$key]));
            }
        }

        return $form;
    }

    /** @param array<string, mixed> $row only an undecided `awaiting_approval` row may be edited */
    public static function canEdit(array $row): bool
    {
        return ($row['status'] ?? '') === 'awaiting_approval' && empty($row['approved_by']) && empty($row['decided_at']);
    }

    /** @param array<string, mixed> $row a `duplicate` can be resolved (#218) but not edited */
    public static function canResolveMatch(array $row): bool
    {
        return in_array($row['status'] ?? '', ['awaiting_approval', 'duplicate'], true)
            && empty($row['approved_by']) && empty($row['decided_at']);
    }

    /**
     * Whether approving this row will not be refused. With $offerAcknowledgement an unresolved date does not
     * hide the button, because the form asks for the acknowledgement; otherwise only a posted answer counts.
     *
     * @param array<string, mixed> $row
     */
    public function canApprove(array $row, bool $offerAcknowledgement = false): bool
    {
        try {
            if ($this->policy->canDecide($row)) {
                return $this->policy->canBulkApprove(
                    $row,
                    $offerAcknowledgement || $this->acknowledged(self::readEditForm($_POST), $row)
                );
            }
            // fields() first: requiresMatchResolution() answers false for an unreadable row, which must block.
            $this->policy->fields($row);

            return ! empty($row['can_retry']) && ! $this->policy->requiresMatchResolution($row);
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * #167: a date typed in where the stored one is missing or different, or the ticked box, answers an
     * unresolved date; a form that posted nothing answers nothing.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $row
     */
    public function acknowledged(array $form, array $row): bool
    {
        try {
            if (! $this->policy->hasUnresolvedDate($row)) {
                return false;
            }
            $date = trim((string) ($form['event_date'] ?? ''));
            $stored = $this->policy->fields($row)['event_date'] ?? null;

            return ($date !== '' && $date !== (is_string($stored) && $stored !== '' ? $stored : null))
                || isset($_POST[self::UNPARSED_DATE_FIELD]);
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * The row's fields for display; an unreadable row degrades to a visible marker instead of failing.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function fields(array $row): array
    {
        try {
            return $this->policy->fields($row);
        } catch (DomainException) {
            return ['title' => '(Invalid event details; needs manual repair)'];
        }
    }

    /** @param array<string, mixed> $row */
    public function unreadable(array $row): bool
    {
        try {
            $this->policy->fields($row);

            return false;
        } catch (DomainException) {
            return true;
        }
    }

    /** @param array<string, mixed> $row */
    public function title(array $row): string
    {
        $title = $this->fields($row)['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? $title : __('(Title unavailable)', 'adct-parish-intake');
    }

    /**
     * Parser notes as sentences: unparsed dates and times always; skipped-section warnings with $warnings,
     * and any other note verbatim with $verbatim (the provenance panel hides nothing).
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public static function noteSentences(array $row, bool $warnings = false, bool $verbatim = false): array
    {
        $notes = json_decode((string) ($row['notes'] ?? ''), true);
        $sentences = [];
        foreach (is_array($notes) ? $notes : [] as $note) {
            if (! is_string($note) || $note === ReviewQueueRepository::MANUAL_NOTE) {
                continue;
            }
            $sentence = UnparsedDateTimeCandidate::describe($note);
            if ($sentence === null && $warnings) {
                $sentence = match (true) {
                    preg_match('/\Apossible_missed_event_after_skipped_section:\s*(\d+)\z/D', $note, $m) === 1
                        => 'Possible missed event after ' . (int) $m[1] . ' skipped sections.',
                    str_starts_with($note, 'skipped_sections:') => 'The parser skipped sections of this message.',
                    default => $verbatim ? $note : null,
                };
            }
            if ($sentence !== null) {
                $sentences[] = $sentence;
            }
        }

        return array_values(array_unique($sentences));
    }

    /**
     * ADR 0028: what the approver is deciding when it is not a plain new event from an email, or null.
     *
     * @param array<string, mixed> $row
     */
    public static function kindSentence(array $row): ?string
    {
        $event = (int) ($row['match_event_id'] ?? 0);
        $kind = match ((string) ($row['match_kind'] ?? 'new')) {
            'update' => 'A change to published event #' . $event . '.',
            'cancellation' => 'A cancellation of published event #' . $event . '; approving it marks the event cancelled.',
            'postponement' => 'A postponement of published event #' . $event . '.',
            default => '',
        };
        $portal = match ((string) ($row['source'] ?? '')) {
            'portal' => 'Sent from My events by ' . (string) ($row['confirmed_by'] ?? 'a parish contact') . '.',
            // ADR 0031: feed text is untrusted, and nobody confirmed it.
            'ics' => 'From calendar source #' . (int) ($row['source_id'] ?? 0) . '; nobody has confirmed it.',
            'pdf_url' => 'Read from PDF source #' . (int) ($row['source_id'] ?? 0) . '; nobody has confirmed it.',
            // ADR 0033: found on a parish website; the parish's yes is its confirmation.
            'rss' => 'Found on web feed source #' . (int) ($row['source_id'] ?? 0) . '; ' . (($row['confirmed_by'] ?? null) !== null
                ? 'the parish confirmed it (' . (string) $row['confirmed_by'] . ').' : 'nobody has confirmed it.'),
            default => '',
        };
        $sentence = trim($kind . ' ' . $portal);

        return $sentence === '' ? null : $sentence;
    }

    /**
     * ADR 0032: which fields the AI filled in, for every screen an approver decides on, or null.
     *
     * @param array<string, mixed> $row
     */
    public static function aiSentence(array $row): ?string
    {
        return AiFilledFields::sentence(CandidateFieldSet::decodeFields($row['fields'] ?? null));
    }

    /** @param array<string, mixed> $row the sentence for an unreadable date only, which is what asks for acknowledgement */
    public static function unparsedDateSentence(array $row): ?string
    {
        $notes = json_decode((string) ($row['notes'] ?? ''), true);
        $unparsed = UnparsedDateTimeCandidate::fromNotes(is_array($notes) ? $notes : []);

        return $unparsed->hasDate()
            ? UnparsedDateTimeCandidate::describe(UnparsedDateTimeCandidate::DATE_REASON . ':' . $unparsed->phrases()[0])
            : null;
    }

    /**
     * Validated candidate ids from a bulk form: 1 to 25 positive integers, none repeated.
     *
     * @param mixed $ids
     * @return list<int>
     */
    public static function bulkIds(mixed $ids): array
    {
        if (! is_array($ids) || $ids === [] || count($ids) > self::MAX_BULK) {
            self::fail(sprintf('Select between 1 and %d review items.', self::MAX_BULK), 400);
        }
        $parsed = [];
        foreach ($ids as $raw) {
            if (! is_string($raw) || preg_match('/\A[1-9][0-9]*\z/D', $raw) !== 1) {
                self::fail('The selected review items are invalid.', 400);
            }
            $parsed[] = (int) $raw;
        }
        if (count(array_unique($parsed)) !== count($parsed)) {
            self::fail('A review item was selected more than once.', 400);
        }

        return $parsed;
    }

    /**
     * Approves or rejects each id; decide() re-resolves scope, so a stale page cannot act out of scope.
     *
     * @param list<int> $ids
     * @return array{changed: int, skipped: int, manual: int}
     */
    public function decideMany(array $ids, string $action, int $userId, string $email, bool $reviewer, string $reason): array
    {
        $outcome = ['changed' => 0, 'skipped' => 0, 'manual' => 0];
        foreach ($ids as $id) {
            try {
                $result = $this->queue->decide($id, $action, $userId, $email, $reviewer, $reason);
                if ($result === 'manual_review') {
                    $outcome['manual']++;
                    continue;
                }
                if ($result !== 'already_decided' && $action === 'approve') {
                    $this->publisher->publish($id);
                }
                $outcome[$result === 'decided' ? 'changed' : 'skipped']++;
            } catch (DomainException $failure) {
                self::fail('Candidate #' . $id . ': ' . $failure->getMessage() . ' Earlier items may have been saved.', 409);
            }
        }

        return $outcome;
    }

    /**
     * Saves an edit, then decides it when $mode asks. The edit lands first, so a publishing failure cannot
     * lose what was typed; an unchanged edit still reaches the decision.
     *
     * @param array<string, mixed> $row the scoped, editable candidate
     * @return CandidateEditResult|array{saved: string, decision?: string} the failed validation, or the redirect query
     */
    public function save(array $row, string $mode, int $userId, string $email, bool $reviewer): CandidateEditResult|array
    {
        // Read before the gate: a date typed in this submission answers #167's question.
        $form = self::readEditForm($_POST);
        if ($mode === 'approve' && ! $this->canApprove($row)) {
            self::fail('This candidate needs manual resolution before it can be approved.', 409);
        }
        $result = $this->validator->validate(
            $this->fields($row),
            CandidateFieldSet::decodeFields($row['recurrence'] ?? null),
            $form
        );
        if ($result->hasErrors()) {
            return $result;
        }
        $id = (int) $row['id'];
        $reason = substr(sanitize_textarea_field(self::postText('reason')), 0, 500);
        $acknowledged = $this->acknowledged($form, $row);
        try {
            $saved = $this->queue->updateFields($id, $result->values, $result->recurrence, $result->changedFields, $userId, $email, $reviewer);
            $decision = null;
            if ($saved !== 'not_editable' && $mode !== 'save') {
                $decision = $this->queue->decide($id, $mode, $userId, $email, $reviewer, $reason, $acknowledged);
                if ($decision === 'decided' && $mode === 'approve') {
                    $this->publisher->publish($id);
                }
            }
        } catch (DomainException $failure) {
            self::fail($failure->getMessage(), 409);
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Candidate save failed: ' . $failure->getMessage());
            self::fail('The candidate could not be saved. Try again in a moment.', 500);
        }
        if ($saved === 'not_editable') {
            self::fail('This candidate was decided while you were editing it.', 409);
        }

        return ['saved' => $saved] + ($decision === null ? [] : ['decision' => $decision]);
    }

    /** A scalar posted field, unslashed; '' when missing or an array. */
    public static function postText(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_scalar($value) ? (string) wp_unslash((string) $value) : '';
    }
}
