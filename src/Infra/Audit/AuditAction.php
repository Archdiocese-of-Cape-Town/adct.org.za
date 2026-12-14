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
    /** The submitter replied to a confirmation email; details list the fields the reply changed (ADR 0029). */
    case SUBMITTER_REPLIED = 'submitter_replied';
    /** Nobody confirmed in time: the draft became `expired` and its links were revoked (ADR 0029). */
    case CONFIRMATION_EXPIRED = 'confirmation_expired';
    /** A directory manager gave a contact a My events account and sent them a sign-in link (ADR 0029). */
    case CONTACT_INVITED = 'contact_invited';
    /** A directory manager ended every session and unused sign-in link of a contact's account (ADR 0029). */
    case CONTACT_SIGNED_OUT = 'contact_signed_out';
    /** The parish reminder job queued an "any events?" email to an overdue parish (ADR 0030). */
    case PARISH_REMINDED = 'parish_reminded';
    /** A directory manager logged a phone call, visit or email to a parish, with its outcome (ADR 0030). */
    case FOLLOW_UP_RECORDED = 'follow_up_recorded';
    /** A calendar, PDF or web feed source queued, revised or withdrew a candidate (ADR 0031, 0033). */
    case FEED_ITEM_RECEIVED = 'feed_item_received';
    /** An administrator marked a calendar or PDF source trusted, or took that away (ADR 0031). */
    case SOURCE_TRUST_CHANGED = 'source_trust_changed';
    /** A web feed item repeated an event already queued or published, so it was linked, not re-created (ADR 0033). */
    case FEED_ITEM_LINKED = 'feed_item_linked';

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
            self::SUBMITTER_REPLIED => 'Submitter replied with changes',
            self::CONFIRMATION_EXPIRED => 'Confirmation expired',
            self::CONTACT_INVITED => 'Contact invited to My events',
            self::CONTACT_SIGNED_OUT => 'Contact signed out everywhere',
            self::PARISH_REMINDED => 'Overdue parish reminded',
            self::FOLLOW_UP_RECORDED => 'Parish follow-up recorded',
            self::FEED_ITEM_RECEIVED => 'Calendar, PDF or web feed item queued',
            self::SOURCE_TRUST_CHANGED => 'Source trust changed',
            self::FEED_ITEM_LINKED => 'Web feed item linked to an existing event',
        };
    }
}
