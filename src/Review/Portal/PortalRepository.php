<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Portal;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Directory\ParishActivity;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Publish\Events\EventPostType;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * What the My events portal reads and writes (ADR 0028). Every read is bounded to the parish IDs the caller
 * passes, and the caller derives those from the directory on every request, never from the form.
 */
class PortalRepository
{
    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly EventCandidateStore $store,
        private readonly AuditLogRepository $audit,
        private readonly ClockInterface $clock,
        private readonly ?ParishActivity $activity = null,
        private readonly ?AttachmentRepository $attachments = null
    ) {
    }

    /**
     * Active parishes this account is a verified contact of: rows linked to this account (wp_user_id, set only by
     * PortalAccounts::invite / linkAccount, a staff action) that still hold the account's own address, and rows
     * added later for an address that already has a row linked to this account (a second parish added after the
     * invite). An address with no row linked to the account never counts, whatever address the account carries,
     * so changing an account's email can not take over another contact's parishes (portal-only accounts cannot
     * change it at all, see OpsModule::keepPortalAccountEmail). A row whose address was changed loses its link
     * (ParishContactRepository::save) and no longer counts. A blocked address has no verified rows.
     *
     * @return array<int, string> parish ID => name
     */
    public function parishesFor(int $userId, string $email): array
    {
        if ($userId < 1 || trim($email) === '') {
            return [];
        }
        $parishes = [];
        foreach ($this->rows($this->database->prepare(
            'SELECT DISTINCT p.id, p.name FROM ' . $this->table('adct_pi_parish_contacts') . ' c'
            . ' JOIN ' . $this->table('adct_pi_parishes') . " p ON p.id = c.parish_id AND p.status = 'active'"
            . " WHERE c.trust = 'verified' AND c.email = %s AND (c.wp_user_id = %d OR (c.wp_user_id IS NULL"
            . ' AND EXISTS (SELECT 1 FROM ' . $this->table('adct_pi_parish_contacts') . ' linked'
            . ' WHERE linked.email = c.email AND linked.wp_user_id = %d)))'
            . ' ORDER BY p.name ASC, p.id ASC',
            strtolower(trim($email)),
            $userId,
            $userId
        )) as $row) {
            $parishes[(int) $row['id']] = (string) $row['name'];
        }

        return $parishes;
    }

    /**
     * Published events of these parishes with a date from 30 days ago onwards, soonest first.
     *
     * @param list<int> $parishIds
     * @return list<array<string, mixed>> id, title, parish_id, status_flag, next_start, last_start (UTC)
     */
    public function events(array $parishIds, int $limit = 50): array
    {
        if ($parishIds === []) {
            return [];
        }
        $now = $this->now();
        $recent = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify('-30 days')->format('Y-m-d H:i:s');
        $occurrences = $this->table('adct_pi_occurrences');

        return $this->rows($this->database->prepare(
            'SELECT p.ID AS id, p.post_title AS title, parish.meta_value AS parish_id, flag.meta_value AS status_flag,'
            . " (SELECT MIN(o.start_utc) FROM {$occurrences} o WHERE o.event_id = p.ID AND o.start_utc >= %s) AS next_start,"
            . " (SELECT MAX(o.start_utc) FROM {$occurrences} o WHERE o.event_id = p.ID AND o.start_utc < %s) AS last_start"
            . ' FROM ' . $this->table('posts') . ' p'
            . ' JOIN ' . $this->table('postmeta') . " parish ON parish.post_id = p.ID AND parish.meta_key = 'parish_id'"
            . ' LEFT JOIN ' . $this->table('postmeta') . " flag ON flag.post_id = p.ID AND flag.meta_key = 'status_flag'"
            . ' WHERE p.post_type = %s AND p.post_status = %s AND parish.meta_value IN (' . self::placeholders($parishIds) . ')'
            . ' HAVING next_start IS NOT NULL OR last_start >= %s'
            . ' ORDER BY next_start IS NULL, next_start ASC, last_start DESC LIMIT %d',
            $now,
            $now,
            EventPostType::POST_TYPE,
            'publish',
            ...[...array_map('strval', $parishIds), $recent, max(1, min(100, $limit))]
        ));
    }

    /**
     * Undecided candidates of these parishes: waiting for the submitter's confirmation or for an approver.
     *
     * @param list<int> $parishIds
     * @return list<array<string, mixed>>
     */
    public function pending(array $parishIds, int $limit = 50): array
    {
        if ($parishIds === []) {
            return [];
        }

        return $this->rows($this->database->prepare(
            'SELECT id, parish_id, fields, match_kind, match_event_id, status, source, created_at FROM '
            . $this->table('adct_pi_event_candidates')
            . " WHERE parish_id IN (" . self::placeholders($parishIds, '%d') . ")"
            . " AND status IN ('draft', 'awaiting_submitter', 'awaiting_approval') AND decided_at IS NULL"
            . ' ORDER BY id DESC LIMIT %d',
            ...[...$parishIds, max(1, min(100, $limit))]
        ));
    }

    /**
     * One published event of these parishes, as candidate fields, or null when it is not the caller's.
     *
     * @param list<int> $parishIds
     * @return array{id: int, title: string, parish_id: int, fields: array<string, mixed>, recurrence: array<string, mixed>}|null
     */
    public function event(int $eventId, array $parishIds): ?array
    {
        $post = $eventId > 0 ? get_post($eventId) : null;
        if (! $post instanceof \WP_Post || $post->post_type !== EventPostType::POST_TYPE || $post->post_status !== 'publish') {
            return null;
        }
        $parishId = (int) get_post_meta($eventId, 'parish_id', true);
        if (! in_array($parishId, $parishIds, true)) {
            return null;
        }
        $meta = [];
        foreach (['parish_id', 'venue_id', 'start_local', 'end_local', 'all_day', 'rrule', 'exdates', 'rdates', 'featured', 'status_flag', 'contact'] as $key) {
            $meta[$key] = get_post_meta($eventId, $key, true);
        }
        $terms = wp_get_object_terms($eventId, EventPostType::TAXONOMY, ['fields' => 'slugs']);
        $type = is_array($terms) && is_string($terms[0] ?? null) ? $terms[0] : null;
        [$fields, $recurrence] = CandidateFieldSet::fromEvent((string) $post->post_title, (string) $post->post_content, $meta, $type);

        return ['id' => $eventId, 'title' => (string) $post->post_title, 'parish_id' => $parishId, 'fields' => $fields, 'recurrence' => $recurrence];
    }

    public function venueIn(int $venueId, int $parishId): bool
    {
        return $this->row($this->database->prepare(
            'SELECT id FROM ' . $this->table('adct_pi_venues') . " WHERE id = %d AND parish_id = %d AND status = 'active'",
            $venueId,
            $parishId
        )) !== null;
    }

    /**
     * Saves a portal submission and its confirmation audit row in one transaction. A change locks its event
     * and is refused while another change to it is still undecided, so two changes cannot race to publish.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     * @param array<string, mixed> $details extra audit details
     * @param array<string, mixed>|null $poster a stored poster's attachment row (PosterUpload::store), saved with the candidate
     */
    public function submit(
        int $parishId,
        array $fields,
        array $recurrence,
        string $kind,
        ?int $eventId,
        string $email,
        bool $contactChange = false,
        array $details = [],
        ?array $poster = null
    ): int {
        $this->execute('START TRANSACTION');
        try {
            if ($eventId !== null) {
                if ($this->row($this->database->prepare('SELECT ID FROM ' . $this->table('posts') . ' WHERE ID = %d FOR UPDATE', $eventId)) === null) {
                    throw new DomainException('That event no longer exists.');
                }
                if ($this->row($this->database->prepare(
                    'SELECT id FROM ' . $this->table('adct_pi_event_candidates')
                    . " WHERE match_event_id = %d AND status = 'awaiting_approval' AND decided_at IS NULL LIMIT 1",
                    $eventId
                )) !== null) {
                    throw new DomainException('A change to this event is already waiting for approval.');
                }
            }
            $now = $this->now();
            $id = $this->store->addSubmission($parishId, $fields, $recurrence, $kind, $eventId, $email, $now, $contactChange);
            if ($poster !== null) {
                if ($this->attachments === null) {
                    throw new RuntimeException('Posters cannot be saved here.');
                }
                // ADR 0037: no email, so the row names its candidate instead of a message.
                $this->attachments->insert(['message_id' => 0, 'candidate_id' => $id, 'created_at' => $now, 'updated_at' => $now] + $poster);
            }
            // ADR 0028: the signed-in contact's submission is their confirmation.
            $this->audit->write($email, AuditAction::SUBMITTER_CONFIRMED, AuditSubjectType::EVENT_CANDIDATE, $id, [
                'source' => 'portal',
                'kind' => $kind,
                'event_id' => $eventId,
                'approved_via' => $contactChange ? 'contact_change' : null,
            ] + $details + ($poster === null ? [] : ['poster' => true]));
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            try {
                $this->execute('ROLLBACK');
            } catch (Throwable) {
                throw new RuntimeException('A portal submission failed and its rollback failed.', 0, $failure);
            }
            throw $failure;
        }
        // ADR 0030: the parish has been heard from; a failure here never undoes the submission.
        try {
            $this->activity?->heardFromPortal($parishId, $email, $this->clock->now());
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] Parish activity was not recorded for portal submission ' . $id . ' (' . get_class($failure) . ').');
        }

        return $id;
    }

    /** @param list<int> $values */
    private static function placeholders(array $values, string $format = '%s'): string
    {
        return implode(', ', array_fill(0, count($values), $format));
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The database prefix is invalid.');
        }

        return '`' . $prefix . $suffix . '`';
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The portal could not read its data: ' . $this->database->lastError());
        }

        return array_values($rows);
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The portal could not read its data: ' . $this->database->lastError());
        }

        return $row;
    }

    private function execute(string $sql): void
    {
        $this->database->clearLastError();
        if ($this->database->query($sql) === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The portal submission could not be saved: ' . $this->database->lastError());
        }
    }
}
