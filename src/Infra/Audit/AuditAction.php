<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

/**
 * Every audit action the plugin writes; values are stored, so cases are append-only (never rename or remove).
 *
 * AuditActionTest checks each case is written somewhere and every write site names a case.
 */
enum AuditAction: string
{
    case APPROVER_APPROVED = 'approver_approved';
    case APPROVER_REJECTED = 'approver_rejected';
    case APPROVER_EDITED = 'approver_edited';
    case SUBMITTER_CONFIRMED = 'submitter_confirmed';
    case SUBMITTER_DENIED = 'submitter_denied';
    case CANDIDATE_PARISH_ASSIGNED = 'candidate_parish_assigned';
    case CANDIDATE_EDITED = 'candidate_edited';
    /** An amendment to a published event was undone; the previous version is live again. */
    case CHANGE_REVERTED = 'change_reverted';
    /** The event itself was wrong and is gone from the public list (terminal, unlike change_reverted). */
    case EVENT_UNPUBLISHED = 'event_unpublished';
    case EVENT_PUBLISHED = 'event_published';
    case CONTACT_VERIFIED = 'contact_verified';
    case CONTACT_BLOCKED = 'contact_blocked';
    case CONTACT_UNBLOCKED = 'contact_unblocked';
    case CONTACT_LINKED = 'contact_linked';
    case CONTACT_CONFIRMED = 'contact_confirmed';
    case CONTACT_EDITED = 'contact_edited';
    case CONTACT_REMOVED = 'contact_removed';
    /** An administrator changed site-wide plugin settings; the details diff never holds a secret. */
    case SETTINGS_UPDATED = 'settings_updated';
    case CANDIDATE_CREATED_BY_HAND = 'candidate_created_by_hand';
    /** An ambiguous parish match was resolved, which also clears the approval block (issue #177). */
    case CANDIDATE_MATCH_RESOLVED = 'candidate_match_resolved';
    /** An approver changed their own notification mode from their email link (issue #169). */
    case APPROVER_NOTIFY_MODE_CHANGED = 'approver_notify_mode_changed';
    /** A reviewer re-sent the confirmation preview; the mail queue row records the recipient (issue #176). */
    case CANDIDATE_CONFIRMATION_RESENT = 'candidate_confirmation_resent';
    /** A person made an event's source material public (issue #172, ADR 0025); details carry the stored name. */
    case SOURCE_MATERIAL_PROMOTED = 'source_material_promoted';
    /** Source material taken back out of public view; the file stays and can be promoted again. */
    case SOURCE_MATERIAL_REMOVED = 'source_material_removed';

    /**
     * Filter dropdown labels, keyed by action value.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];

        foreach (self::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    private function label(): string
    {
        return match ($this) {
            self::APPROVER_APPROVED => 'Approver approved',
            self::APPROVER_REJECTED => 'Approver rejected',
            self::APPROVER_EDITED => 'Approver edited',
            self::SUBMITTER_CONFIRMED => 'Submitter confirmed',
            self::SUBMITTER_DENIED => 'Submitter denied',
            self::CANDIDATE_PARISH_ASSIGNED => 'Parish assigned',
            self::CANDIDATE_EDITED => 'Candidate edited',
            self::CHANGE_REVERTED => 'Change reverted',
            self::EVENT_UNPUBLISHED => 'Event taken off the events page',
            self::EVENT_PUBLISHED => 'Event published',
            self::CONTACT_VERIFIED => 'Contact verified',
            self::CONTACT_BLOCKED => 'Contact blocked',
            self::CONTACT_UNBLOCKED => 'Contact unblocked',
            self::CONTACT_LINKED => 'Contact linked',
            self::CONTACT_CONFIRMED => 'Contact confirmed',
            self::CONTACT_EDITED => 'Contact edited',
            self::CONTACT_REMOVED => 'Contact removed',
            self::SETTINGS_UPDATED => 'Settings updated',
            self::CANDIDATE_CREATED_BY_HAND => 'Event started by hand',
            self::CANDIDATE_MATCH_RESOLVED => 'Ambiguous match resolved',
            self::APPROVER_NOTIFY_MODE_CHANGED => 'Approver email mode changed',
            self::CANDIDATE_CONFIRMATION_RESENT => 'Confirmation preview resent',
            self::SOURCE_MATERIAL_PROMOTED => 'Source material published with event',
            self::SOURCE_MATERIAL_REMOVED => 'Source material taken off the event',
        };
    }
}
