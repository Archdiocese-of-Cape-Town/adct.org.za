<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

/** What an audit row's subject_id points at; 0 for actions not about one row (e.g. settings). */
final class AuditSubjectType
{
    public const EVENT_CANDIDATE = 'event_candidate'; // adct_pi_event_candidates.id
    public const EVENT_CHANGE = 'event_change'; // adct_pi_event_changes.id
    public const PARISH_CONTACT = 'parish_contact'; // adct_pi_parish_contacts.id
    public const PARISH = 'parish'; // adct_pi_parishes.id
    public const EVENT = 'event'; // wp_posts.ID of the published event
    public const SETTINGS = 'settings';
    public const APPROVAL_PREFERENCE = 'approval_preference'; // the approver's WordPress user ID (issue #169)
    public const SOURCE = 'source'; // adct_pi_sources.id (ADR 0031)

    /**
     * Filter dropdown labels, keyed by subject type.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::EVENT_CANDIDATE => 'Event candidate',
            self::EVENT_CHANGE => 'Event change',
            self::PARISH_CONTACT => 'Parish contact',
            self::PARISH => 'Parish',
            self::EVENT => 'Published event',
            self::SETTINGS => 'Plugin settings',
            self::APPROVAL_PREFERENCE => 'Approver email preference',
            self::SOURCE => 'Source',
        ];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_keys(self::labels());
    }

    private function __construct()
    {
    }
}
