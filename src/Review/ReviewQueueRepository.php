<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Confirm\ResendCooldown;
use ADCT\ParishIntake\Core\Matching\MatchReviewPolicy;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Review\ReviewQueuePolicy;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The review queue's reads and writes, scoped per caller: a reviewer sees everything, a dean only
 * candidates whose parish is in a deanery they actively approve for (ADR 0008). Every write re-reads
 * the row FOR UPDATE under that scope and lands as one conditional UPDATE, so the first to act wins.
 */
final class ReviewQueueRepository
{
    public const TABS = [
        'awaiting_approval' => 'Awaiting approval',
        'unknown_senders' => 'Unknown senders',
        'low_confidence' => 'Low confidence',
        'failed' => 'Failed',
        'awaiting_submitter' => 'Awaiting submitter',
        'expired' => 'Expired',
        'recently_published' => 'Recently published',
        'recently_decided' => 'Recent decisions',
        'recent_changes' => 'Recent changes',
    ];

    /** Marks a candidate a person typed in; deliberately not a parser warning such as `unknown_sender`. */
    public const MANUAL_NOTE = 'manual_entry';

    private readonly string $candidates;
    private readonly string $messages;
    private readonly string $parishes;
    private readonly string $deaneries;
    private readonly string $approvers;
    private readonly string $contacts;
    private readonly string $venues;
    private readonly string $audit;
    private readonly string $changes;
    private readonly string $postmeta;

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly ClockInterface $clock,
        private readonly ReviewQueuePolicy $policy = new ReviewQueuePolicy(),
        private readonly float $confidenceThreshold = 0.55
    ) {
        if ($confidenceThreshold < 0 || $confidenceThreshold > 1) {
            throw new InvalidArgumentException('The confidence threshold must be between zero and one.');
        }
        $prefix = $database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new InvalidArgumentException('The database prefix is invalid.');
        }
        foreach ([
            'candidates' => 'adct_pi_event_candidates', 'messages' => 'adct_pi_inbound_messages',
            'parishes' => 'adct_pi_parishes', 'deaneries' => 'adct_pi_deaneries',
            'approvers' => 'adct_pi_deanery_approvers', 'contacts' => 'adct_pi_parish_contacts',
            'venues' => 'adct_pi_venues', 'audit' => 'adct_pi_audit_log', 'changes' => 'adct_pi_event_changes',
            'postmeta' => 'postmeta',
        ] as $property => $table) {
            $this->{$property} = "`{$prefix}{$table}`";
        }
    }

    /** @return array<string, int> */
    public function counts(int $userId, string $email, bool $reviewer, string $search = ''): array
    {
        $counts = array_fill_keys(array_keys(self::TABS), 0);
        $counts['primary_approval'] = 0;
        [$where, $args] = $this->where($userId, $email, $reviewer, $search);
        $category = $this->category();
        $query = "SELECT category, COUNT(*) AS total, SUM(status = 'awaiting_approval') AS awaiting "
            . "FROM (SELECT {$category} AS category, c.status FROM {$this->candidates} c "
            . "LEFT JOIN {$this->messages} m ON m.id = c.message_id "
            . "LEFT JOIN {$this->parishes} p ON p.id = c.parish_id {$where}) items GROUP BY category";
        foreach ($this->rows($this->prepared($query, $args)) as $row) {
            $key = (string) $row['category'];
            if ($key === 'approval') {
                $counts['primary_approval'] = (int) $row['total'];
            } elseif (array_key_exists($key, $counts)) {
                $counts[$key] = (int) $row['total'];
            } else {
                throw new RuntimeException('A review queue category was not recognized.');
            }
            $counts['awaiting_approval'] += (int) $row['awaiting'];
        }
        return $counts;
    }

    /** @return list<array<string, mixed>> */
    public function find(string $tab, int $userId, string $email, bool $reviewer, string $search, int $limit, int $offset): array
    {
        if (! array_key_exists($tab, self::TABS)) {
            throw new InvalidArgumentException('Unknown review queue tab.');
        }
        if ($tab === 'recent_changes') {
            return [];
        }
        [$where, $args] = $this->where($userId, $email, $reviewer, $search);
        $category = $this->category();
        [$retryEligibility, $retryArgs] = $this->retryEligibility($userId, $email);
        $select = "SELECT c.*, COALESCE(m.sender_email, c.confirmed_by) AS sender_email, p.name AS parish_name, "
            . "{$category} AS category, {$retryEligibility} FROM {$this->candidates} c "
            . "LEFT JOIN {$this->messages} m ON m.id = c.message_id "
            . "LEFT JOIN {$this->parishes} p ON p.id = c.parish_id {$where}";
        if ($tab === 'awaiting_approval') {
            $select .= " AND c.status = 'awaiting_approval'";
        } else {
            $select .= ' AND ' . $category . ' = %s';
            $args[] = $tab;
        }
        $args[] = max(1, min(50, $limit));
        $args[] = max(0, $offset);
        return $this->rows($this->prepared(
            $select . ' ORDER BY c.updated_at DESC, c.id DESC LIMIT %d OFFSET %d',
            [...$retryArgs, ...$args]
        ));
    }

    /** @return array<string, mixed>|null */
    public function findScoped(int $id, int $userId, string $email, bool $reviewer): ?array
    {
        [$where, $args] = $this->where($userId, $email, $reviewer, '');
        $args[] = $id;
        return $this->row($this->prepared(
            "SELECT c.*, COALESCE(m.sender_email, c.confirmed_by) AS sender_email, p.name AS parish_name FROM {$this->candidates} c "
            . "LEFT JOIN {$this->messages} m ON m.id = c.message_id "
            . "LEFT JOIN {$this->parishes} p ON p.id = c.parish_id {$where} AND c.id = %d",
            $args
        ));
    }

    /** The same rule as findScoped(), named for a caller holding the archdiocese-wide capability. */
    public function findScopedForReviewer(int $id, int $userId, string $email): ?array
    {
        return $this->findScoped($id, $userId, $email, true);
    }

    /**
     * Changes to published events, scoped by the candidate's parish or the event's `parish_id` meta.
     *
     * @return list<array<string, mixed>>
     */
    public function recentChanges(int $userId, string $email, bool $reviewer, int $limit = 25): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('The reviewer ID must be positive.');
        }
        return $this->rows($this->changeQuery($userId, $reviewer, '', [], 'ORDER BY ch.created_at DESC, ch.id DESC LIMIT %d', [max(1, min(100, $limit))]));
    }

    /** One change, or null when it is not this caller's to see or revert. */
    public function findScopedChange(int $changeId, int $userId, string $email, bool $reviewer): ?array
    {
        if ($changeId < 1) {
            throw new InvalidArgumentException('The change ID must be positive.');
        }
        return $this->row($this->changeQuery($userId, $reviewer, 'ch.id = %d AND ', [$changeId], '', []));
    }

    /** The message a candidate came from; callers authorise through findScoped() first. */
    public function findMessageOf(int $id): ?int
    {
        $row = $this->row($this->database->prepare("SELECT message_id FROM {$this->candidates} WHERE id = %d", self::positive($id)));

        return $row === null || ! isset($row['message_id']) ? null : (int) $row['message_id'];
    }

    /** @return list<array<string, mixed>> the candidate's audit entries, newest first */
    public function history(int $id, int $limit = 25): array
    {
        return $this->rows($this->database->prepare(
            "SELECT actor, action, details, created_at FROM {$this->audit} "
            . "WHERE subject_type = %s AND subject_id = %d ORDER BY created_at DESC, id DESC LIMIT %d",
            'event_candidate',
            self::positive($id),
            max(1, min(100, $limit))
        ));
    }

    /**
     * A blank `awaiting_approval` candidate on the same message and parish as the one the person is on,
     * read under lock and never from the request; it still needs the ordinary approval to publish.
     */
    public function createManualCandidate(int $sourceCandidateId, string $actor, bool $reviewer, ?int $attachmentId = null): int
    {
        if ($sourceCandidateId < 1) {
            throw new InvalidArgumentException('A manual entry needs a candidate to start from.');
        }

        return $this->transaction(function () use ($sourceCandidateId, $actor, $reviewer, $attachmentId): int {
            $source = $this->row($this->database->prepare(
                "SELECT id, message_id, parish_id FROM {$this->candidates} WHERE id = %d FOR UPDATE",
                $sourceCandidateId
            ));
            if ($source === null) {
                throw new RuntimeException('The candidate this event is being typed from is no longer available.');
            }
            $messageId = (int) ($source['message_id'] ?? 0);
            if ($messageId < 1) {
                throw new RuntimeException('The candidate this event is being typed from has no stored email.');
            }
            $blockIndex = $this->nextBlockIndex($messageId);
            $now = $this->timestamp();
            $inserted = $this->execute($this->database->prepare(
                "INSERT INTO {$this->candidates}"
                . ' (`message_id`, `block_index`, `parish_id`, `fields`, `confidence`,'
                . ' `parser_version`, `notes`, `match_kind`, `status`, `created_at`, `updated_at`)'
                . ' VALUES (%d, %d, %d, %s, %f, %s, %s, %s, %s, %s, %s)',
                $messageId,
                $blockIndex,
                (int) ($source['parish_id'] ?? 0),
                '{}', // the queue insists `fields` decodes to an object
                0.0,
                '',
                json_encode([self::MANUAL_NOTE], JSON_THROW_ON_ERROR),
                'new',
                'awaiting_approval',
                $now,
                $now
            ));
            $id = $inserted === 1 ? $this->database->insertId() : 0;
            if ($id < 1) {
                throw new RuntimeException('The manual event could not be saved: ' . $this->database->lastError());
            }
            $this->audit($actor, 'candidate_created_by_hand', $id, [
                'role' => self::role($reviewer),
                'source_candidate_id' => $sourceCandidateId,
            ] + ($attachmentId === null ? [] : ['attachment_id' => $attachmentId]), $now);

            return $id;
        });
    }

    /** The next free `block_index` on a message, read under lock so two people cannot take the same one. */
    private function nextBlockIndex(int $messageId): int
    {
        $highest = -1;
        foreach ($this->rows($this->database->prepare(
            "SELECT block_index FROM {$this->candidates} WHERE message_id = %d ORDER BY block_index ASC FOR UPDATE",
            $messageId
        )) as $row) {
            $index = filter_var($row['block_index'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (! is_int($index)) {
                throw new RuntimeException('An existing event candidate has an invalid block index.');
            }
            $highest = max($highest, $index);
        }

        return $highest + 1;
    }

    /** Items still awaiting approval since before $cutoff, for the health screen. */
    public function countOverdueApprovals(string $cutoff): int
    {
        $row = $this->row($this->database->prepare(
            "SELECT COUNT(*) AS total FROM {$this->candidates}"
            . " WHERE status = %s AND approved_by IS NULL AND decided_at IS NULL AND updated_at < %s",
            'awaiting_approval',
            $cutoff
        ));

        return (int) ($row['total'] ?? 0);
    }

    /**
     * First to act wins: one conditional UPDATE inside the caller's scope.
     *
     * @param bool $acknowledgedUnparsedDate #167: the approver has seen that the notice's date could not be read
     * @return 'decided'|'already_decided'|'manual_review'|'retry'
     */
    public function decide(
        int $id,
        string $action,
        int $userId,
        string $email,
        bool $reviewer,
        string $reason = '',
        bool $acknowledgedUnparsedDate = false
    ): string {
        if ($id < 1 || ! in_array($action, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid review decision.');
        }
        $this->execute('START TRANSACTION');
        try {
            $candidate = $this->lockedCandidate($id, $userId, $email, $reviewer);
            if ($candidate === null) {
                throw new DomainException('This candidate is outside your review queue.');
            }
            $refusal = null;
            if ($action === 'approve'
                && in_array($candidate['status'], ['awaiting_approval', 'duplicate'], true)
                && $this->policy->requiresMatchResolution($candidate)) {
                $refusal = 'manual_review';
            } elseif (! $this->policy->canDecide($candidate)) {
                $refusal = $action === 'approve' && ! empty($candidate['can_retry']) ? 'retry' : 'already_decided';
            } elseif ($action === 'approve' && ! $this->policy->canBulkApprove($candidate, $acknowledgedUnparsedDate)) {
                $refusal = 'manual_review';
            }
            if ($refusal !== null) {
                $this->execute('COMMIT');
                return $refusal;
            }
            $now = $this->timestamp();
            [$scope, $scopeArgs] = $this->scope($userId, $reviewer);
            [$set, $values] = $action === 'approve'
                ? ['approved_by = %s, approved_at = %s, approved_via = %s, decided_by = %s, decided_at = %s, updated_at = %s',
                    [$email, $now, self::role($reviewer), $email, $now, $now]]
                : ['status = %s, decided_by = %s, decided_at = %s, decision_note = %s, updated_at = %s',
                    ['rejected', $email, $now, $reason, $now]];
            $updated = $this->execute($this->prepared(
                "UPDATE {$this->candidates} c SET {$set} WHERE c.id = %d AND c.status = %s "
                . "AND c.approved_by IS NULL AND c.decided_at IS NULL AND {$scope}",
                [...$values, $id, 'awaiting_approval', ...$scopeArgs]
            ));
            if ($updated !== 1) {
                $this->execute('ROLLBACK');
                return 'already_decided';
            }
            $this->audit($email, $action === 'approve' ? 'approver_approved' : 'approver_rejected', $id, [
                'role' => self::role($reviewer),
                'reason' => $action === 'reject' ? $reason : null,
            ], $now);
            $this->execute('COMMIT');
            return 'decided';
        } catch (Throwable $failure) {
            $this->rollback($failure);
            throw $failure;
        }
    }

    /**
     * Assign or (on the resolve route) clear a candidate's parish and venue; $resolveMatch also removes the
     * two ambiguity keys (#177) and accepts a `duplicate`, writing it back to `awaiting_approval` (#218).
     * The new parish, and the venue's parish, must be in the caller's scope.
     */
    public function assignParish(
        int $id,
        int $parishId,
        int $userId,
        string $email,
        bool $reviewer = true,
        ?int $venueId = null,
        bool $resolveMatch = false
    ): bool {
        self::positive($id);
        if ($parishId < 1 && ! $resolveMatch) {
            throw new InvalidArgumentException('Select an active parish.');
        }
        $this->execute('START TRANSACTION');
        try {
            $candidate = $this->lockedCandidate($id, $userId, $email, $reviewer);
            $resolvable = $resolveMatch ? ['awaiting_approval', 'duplicate'] : ['awaiting_approval'];
            if ($candidate === null || ! in_array($candidate['status'], $resolvable, true)
                || ! empty($candidate['approved_by']) || ! empty($candidate['decided_at'])) {
                throw new DomainException('Only an undecided candidate can be assigned a parish.');
            }
            $fields = $this->policy->fields($candidate);
            $this->assertPlacement(
                $parishId,
                $venueId ?? (int) ($fields['venue_id'] ?? 0),
                $userId,
                $reviewer,
                $resolveMatch
                    ? 'That venue belongs to another parish. Choose a venue of the parish you selected, or leave the venue blank.'
                    : 'The existing venue belongs to another parish; resolve the venue first.'
            );
            $previous = (int) ($candidate['parish_id'] ?? 0);
            $previousReview = MatchReviewPolicy::requiresManualReview($fields);
            if ($previous === $parishId
                && ($venueId === null || $venueId === (int) ($fields['venue_id'] ?? 0))
                && (! $resolveMatch || ! $previousReview)) {
                $this->execute('COMMIT');
                return false;
            }
            self::put($fields, 'parish_id', $parishId);
            if ($venueId !== null) {
                self::put($fields, 'venue_id', $venueId);
            }
            if ($resolveMatch) {
                unset($fields['match_review_required'], $fields['matched_candidate_id']);
            }
            $now = $this->timestamp();
            // The status and parish the row was locked under guard the write, so two resolutions cannot both land.
            $lockedStatus = (string) $candidate['status'];
            $movesStatus = $resolveMatch && $lockedStatus !== 'awaiting_approval';
            $previousGuard = $candidate['parish_id'] === null ? 'parish_id IS NULL' : 'parish_id = %d';
            $sets = "SET parish_id = NULLIF(%s, ''), fields = %s" . ($movesStatus ? ', status = %s' : '');
            $values = [
                $parishId > 0 ? (string) $parishId : '',
                json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ...($movesStatus ? ['awaiting_approval'] : []),
                $now,
                $id,
                $lockedStatus,
                ...($candidate['parish_id'] === null ? [] : [(int) $candidate['parish_id']]),
            ];
            $updated = $this->execute($this->database->prepare(
                "UPDATE {$this->candidates} {$sets}, updated_at = %s "
                . 'WHERE id = %d AND status = %s AND approved_by IS NULL AND decided_at IS NULL'
                . " AND {$previousGuard}",
                ...$values
            ));
            if ($updated !== 1) {
                $this->execute('ROLLBACK');
                return false;
            }
            $details = [
                'role' => self::role($reviewer),
                'from_parish_id' => $previous ?: null,
                'to_parish_id' => $parishId > 0 ? $parishId : null,
                'venue_id' => $venueId,
                'left_unassigned' => $parishId < 1,
                'sender_trust_changed' => false,
                'match_review_cleared' => $resolveMatch ? $previousReview : null,
            ] + ($movesStatus ? ['from_status' => $lockedStatus, 'to_status' => 'awaiting_approval'] : []);
            $this->audit($email, $resolveMatch ? 'candidate_match_resolved' : 'candidate_parish_assigned', $id, $details, $now);
            $this->execute('COMMIT');
            return true;
        } catch (Throwable $failure) {
            $this->rollback($failure);
            throw $failure;
        }
    }

    /** When this candidate's confirmation was last resent (an instant, read from the audit trail), or null. */
    public function lastConfirmationResentAt(int $id): ?DateTimeImmutable
    {
        $row = $this->row($this->database->prepare(
            "SELECT created_at FROM {$this->audit} WHERE subject_type = %s AND subject_id = %d AND action = %s "
            . 'ORDER BY created_at DESC, id DESC LIMIT 1',
            'event_candidate',
            self::positive($id),
            AuditAction::CANDIDATE_CONFIRMATION_RESENT->value
        ));
        if ($row === null || ! is_string($row['created_at'] ?? null)) {
            return null;
        }
        $resentAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['created_at'], new DateTimeZone('UTC'));

        return $resentAt === false ? null : $resentAt;
    }

    /**
     * Claims a confirmation resend under lock, enforcing the cooldown in the transaction that writes the audit
     * row, so a crafted POST or two simultaneous presses cannot get past it. The row is kept even if the send fails.
     *
     * @return int the inbound message to render from
     * @throws ResendCooldown inside the cooldown
     */
    public function bookConfirmationResend(
        int $id,
        int $userId,
        string $email,
        bool $reviewer,
        DateTimeImmutable $requestedAt,
        int $cooldownSeconds
    ): int {
        self::positive($id);
        if ($cooldownSeconds < 0) {
            throw new InvalidArgumentException('The resend cooldown cannot be negative.');
        }

        return $this->transaction(function () use ($id, $userId, $email, $reviewer, $requestedAt, $cooldownSeconds): int {
            $candidate = $this->lockedCandidate($id, $userId, $email, $reviewer);
            if ($candidate === null) {
                throw new DomainException('That event is no longer available to you.');
            }
            $lastResentAt = $this->lastConfirmationResentAt($id);
            if ($lastResentAt !== null) {
                $retryAfter = $lastResentAt->modify('+' . $cooldownSeconds . ' seconds');
                if ($requestedAt < $retryAfter) {
                    throw new ResendCooldown($lastResentAt, $retryAfter, $id);
                }
            }
            $messageId = (int) ($candidate['message_id'] ?? 0);
            if ($messageId < 1) {
                throw new DomainException('This event has no message to resend a confirmation for.');
            }
            $utc = new DateTimeZone('UTC');
            $this->audit($email, AuditAction::CANDIDATE_CONFIRMATION_RESENT->value, $id, [
                'role' => self::role($reviewer),
                'message_id' => $messageId,
                'cooldown_seconds' => $cooldownSeconds,
                'next_allowed_at' => $requestedAt->modify('+' . $cooldownSeconds . ' seconds')->setTimezone($utc)->format('Y-m-d H:i:s'),
            ], $requestedAt->setTimezone($utc)->format('Y-m-d H:i:s'));

            return $messageId;
        });
    }

    /**
     * Writes a reviewer's corrected `fields` and `recurrence` to an undecided candidate in scope.
     *
     * The column follows `fields['parish_id']` only when a positive one is present (an absent key keeps the
     * stored parish; clearing is assignParish()'s act). A changed parish, and the venue's parish, must be in
     * the caller's scope, so a dean cannot move an item into another deanery.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     * @param list<string> $changedFields
     * @return 'saved'|'unchanged'|'not_editable'
     */
    public function updateFields(
        int $id,
        array $fields,
        array $recurrence,
        array $changedFields,
        int $userId,
        string $email,
        bool $reviewer
    ): string {
        self::positive($id);
        $this->execute('START TRANSACTION');
        try {
            $candidate = $this->lockedCandidate($id, $userId, $email, $reviewer);
            if ($candidate === null) {
                throw new DomainException('This candidate is outside your review queue.');
            }
            if ($candidate['status'] !== 'awaiting_approval' || ! empty($candidate['approved_by']) || ! empty($candidate['decided_at'])) {
                $this->execute('COMMIT');
                return 'not_editable';
            }
            if ($changedFields === []) {
                $this->execute('COMMIT');
                return 'unchanged';
            }
            $stored = $candidate['parish_id'] === null ? null : (int) $candidate['parish_id'];
            $parishId = isset($fields['parish_id']) && (int) $fields['parish_id'] > 0 ? (int) $fields['parish_id'] : $stored;
            $venueId = (int) ($fields['venue_id'] ?? 0);
            $storedVenue = (int) (CandidateFieldSet::decodeFields($candidate['fields'] ?? null)['venue_id'] ?? 0);
            if ($parishId !== $stored && $venueId > 0 && $venueId === $storedVenue && ! $this->venueIn($venueId, (int) $parishId)) {
                // Moving the event to another parish drops the old parish's venue rather than refusing the edit.
                self::put($fields, 'venue_id', $venueId = 0);
                $changedFields[] = 'venue_id';
            }
            if ($parishId !== $stored || ($venueId > 0 && $venueId !== $storedVenue)) {
                $this->assertPlacement((int) $parishId, $venueId, $userId, $reviewer, 'That venue belongs to another parish.', $parishId !== $stored);
            }
            $now = $this->timestamp();
            $updated = $this->execute($this->database->prepare(
                "UPDATE {$this->candidates} SET fields = %s, recurrence = %s, parish_id = NULLIF(%s, ''), updated_at = %s "
                . 'WHERE id = %d AND status = %s AND approved_by IS NULL AND decided_at IS NULL',
                json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                // NULL, not '[]', for a cleared rule: the parser and the publisher tell the two apart.
                $recurrence === [] ? null : json_encode($recurrence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $parishId === null ? '' : (string) $parishId,
                $now,
                $id,
                'awaiting_approval'
            ));
            if ($updated !== 1) {
                $this->execute('ROLLBACK');
                return 'not_editable';
            }
            $this->audit($email, 'candidate_edited', $id, [
                'role' => self::role($reviewer),
                'changed_fields' => array_values($changedFields),
            ] + ($parishId !== $stored ? ['from_parish_id' => $stored, 'to_parish_id' => $parishId] : []), $now);
            $this->execute('COMMIT');
            return 'saved';
        } catch (Throwable $failure) {
            $this->rollback($failure);
            throw $failure;
        }
    }

    /**
     * Active parishes, limited for a dean to the deaneries they approve for.
     *
     * @return list<array<string, mixed>>
     */
    public function activeParishes(int $userId = 0, bool $reviewer = true): array
    {
        [$scope, $args] = $reviewer ? ['1 = 1', []] : [$this->deanScope('p.id'), [$userId]];

        return $this->rows($this->database->prepare(
            "SELECT p.id, p.name FROM {$this->parishes} p WHERE p.status = %s AND {$scope} ORDER BY p.name ASC",
            'active',
            ...$args
        ));
    }

    /**
     * Refuses a parish that is not active or not in the caller's scope, and a venue outside that parish.
     * A parish of 0 (left unassigned) needs no scope; a venue then has nowhere to belong.
     */
    private function assertPlacement(int $parishId, int $venueId, int $userId, bool $reviewer, string $venueMessage, bool $checkParish = true): void
    {
        if ($parishId > 0 && $checkParish) {
            [$scope, $args] = $reviewer ? ['1 = 1', []] : [$this->deanScope('id'), [$userId]];
            if ($this->row($this->database->prepare(
                "SELECT id FROM {$this->parishes} WHERE id = %d AND status = %s AND {$scope}",
                $parishId,
                'active',
                ...$args
            )) === null) {
                throw new DomainException($reviewer ? 'Select an active parish.' : 'Select an active parish in your deaneries.');
            }
        }
        if ($venueId > 0 && $parishId > 0 && ! $this->venueIn($venueId, $parishId)) {
            throw new DomainException($venueMessage);
        }
    }

    private function venueIn(int $venueId, int $parishId): bool
    {
        return $parishId > 0 && $this->row($this->database->prepare(
            "SELECT id FROM {$this->venues} WHERE id = %d AND parish_id = %d",
            $venueId,
            $parishId
        )) !== null;
    }

    /** @return array<string, mixed>|null */
    private function lockedCandidate(int $id, int $userId, string $email, bool $reviewer): ?array
    {
        [$scope, $args] = $this->scope($userId, $reviewer);
        [$retryEligibility, $retryArgs] = $this->retryEligibility($userId, $email);
        return $this->row($this->prepared(
            "SELECT c.*, {$retryEligibility} FROM {$this->candidates} c "
            . "WHERE c.id = %d AND {$scope} FOR UPDATE",
            [...$retryArgs, $id, ...$args]
        ));
    }

    /**
     * Whether an approved-but-unpublished candidate may be retried by this caller: its approver, a dean of
     * the same deanery when a dean (or self-approval) approved it, or anyone in scope for a portal contact
     * change (its "approver" is the submitting contact, who has no queue; the publisher re-checks the
     * authority live). It deliberately does not read `decided_at`: a self-approval and a contact change
     * record `approved_*` but never `decided_*`, and a failed publication of either would otherwise be
     * stranded with no screen able to retry it.
     *
     * @return array{string, list<int|string>}
     */
    private function retryEligibility(int $userId, string $email): array
    {
        return [
            "CASE WHEN c.status = 'awaiting_approval' AND c.approved_by IS NOT NULL "
            . "AND TRIM(c.approved_by) <> '' "
            . "AND (LOWER(c.approved_by) = LOWER(%s) OR c.approved_via = 'contact_change' "
            . "OR (c.approved_via IN ('dean', 'self') AND EXISTS ("
            . "SELECT 1 FROM {$this->parishes} retry_parish "
            . "INNER JOIN {$this->deaneries} retry_deanery "
            . "ON retry_deanery.id = retry_parish.deanery_id AND retry_deanery.status = 'active' "
            . "INNER JOIN {$this->approvers} retry_approver "
            . "ON retry_approver.deanery_id = retry_deanery.id AND retry_approver.active = 1 "
            . "AND retry_approver.wp_user_id = %d "
            . "WHERE retry_parish.id = c.parish_id "
            . "AND LOWER(retry_approver.email) = LOWER(c.approved_by)))) THEN 1 ELSE 0 END AS can_retry",
            [$email, $userId],
        ];
    }

    /** @return array{string, list<int|string>} */
    private function scope(int $userId, bool $reviewer, string $parish = 'c.parish_id'): array
    {
        return $reviewer ? ['1 = 1', []] : [$this->deanScope($parish), [$userId]];
    }

    /** The deanery predicate: $parish lies in an active deanery with an active approver row for the user. */
    private function deanScope(string $parish): string
    {
        return "EXISTS (SELECT 1 FROM {$this->parishes} scoped_parish "
            . "INNER JOIN {$this->deaneries} d ON d.id = scoped_parish.deanery_id AND d.status = 'active' "
            . "INNER JOIN {$this->approvers} a ON a.deanery_id = d.id AND a.active = 1 "
            . "WHERE scoped_parish.id = {$parish} AND a.wp_user_id = %d)";
    }

    /**
     * A change belongs to its candidate's parish or, for an event edited after publication, the event's
     * `parish_id` meta; the list and the single lookup share this one rule.
     *
     * @param list<int|string> $conditionArgs
     * @param list<int|string> $tailArgs
     */
    private function changeQuery(int $userId, bool $reviewer, string $condition, array $conditionArgs, string $tail, array $tailArgs): string
    {
        $parish = "COALESCE(c.parish_id, NULLIF(TRIM(meta.meta_value), ''))";
        [$scope, $args] = $this->scope($userId, $reviewer, $parish);

        return $this->prepared(
            'SELECT ch.id, ch.event_id, ch.candidate_id, ch.actor, ch.kind, ch.notified_at, '
            . 'ch.reverted_by, ch.reverted_at, ch.created_at, '
            . "{$parish} AS parish_id, p.name AS parish_name "
            . "FROM {$this->changes} ch "
            . "LEFT JOIN {$this->candidates} c ON c.id = ch.candidate_id "
            . "LEFT JOIN {$this->postmeta} meta ON meta.post_id = ch.event_id "
            . " AND meta.meta_key = 'parish_id' "
            . "LEFT JOIN {$this->parishes} p ON p.id = {$parish} "
            . "WHERE {$condition}{$parish} IS NOT NULL AND ({$scope}) {$tail}",
            [...$conditionArgs, ...$args, ...$tailArgs]
        );
    }

    /** @return array{string, list<int|string>} */
    private function where(int $userId, string $email, bool $reviewer, string $search): array
    {
        [$scope, $args] = $this->scope($userId, $reviewer);
        $where = "WHERE {$scope} AND c.status != 'superseded' "
            . "AND (c.status != 'duplicate' OR " . MatchReviewPolicy::PENDING_MATCH_SQL . ') '
            . "AND (c.status NOT IN ('published','rejected','expired') OR c.updated_at >= %s)";
        $args[] = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))
            ->modify('-30 days')->format('Y-m-d H:i:s');
        if ($search !== '') {
            $like = '%' . $this->database->escapeLike($search) . '%';
            $where .= " AND (m.sender_email LIKE %s OR p.name LIKE %s OR "
                . "CASE WHEN JSON_VALID(c.fields) THEN {$this->database->jsonText('c.fields', '$.title')} "
                . "ELSE '' END LIKE %s)";
            array_push($args, $like, $like, $like);
        }
        return [$where, $args];
    }

    /** One first-match CASE that files every candidate under exactly one tab. */
    private function category(): string
    {
        // Notes are a list of strings, and a quote inside one is stored escaped, so the quoted word is always a whole
        // note. INSTR because WordPress Playground's SQLite has no JSON_CONTAINS (#258).
        $unknown = "(c.parish_id IS NULL OR m.sender_email IS NULL "
            . "OR CASE WHEN JSON_VALID(c.notes) THEN INSTR(c.notes, '\"unknown_sender\"') > 0 ELSE 0 END "
            . "OR NOT EXISTS (SELECT 1 FROM {$this->contacts} contact "
            . "WHERE contact.parish_id = c.parish_id AND contact.email = m.sender_email "
            . "AND contact.trust = 'verified'))";
        $threshold = number_format($this->confidenceThreshold, 3, '.', '');
        return "CASE WHEN c.status = 'published' THEN 'recently_published' "
            . "WHEN c.status = 'rejected' THEN 'recently_decided' "
            . "WHEN c.status = 'awaiting_approval' AND (c.approved_by IS NOT NULL OR c.decided_at IS NOT NULL) THEN 'failed' "
            // ADR 0029: the submitter never answered; read-only, kept 30 days like a decision.
            . "WHEN c.status = 'expired' THEN 'expired' "
            . "WHEN c.status IN ('failed','approved') THEN 'failed' "
            . "WHEN c.status = 'draft' AND m.confirmation_status IN ('failed','suppressed') THEN 'failed' "
            . "WHEN c.status IN ('draft','awaiting_submitter') THEN 'awaiting_submitter' "
            // ADR 0028: a portal submission comes from a contact verified when it was sent, with no message.
            . "WHEN c.status = 'awaiting_approval' AND c.source = 'portal' THEN 'approval' "
            // ADR 0031, 0033: a calendar, PDF or web feed source has no sender; its scores still sort it.
            . "WHEN c.status = 'awaiting_approval' AND c.source IN ('ics','pdf_url','rss') AND c.confidence < {$threshold} THEN 'low_confidence' "
            . "WHEN c.status = 'awaiting_approval' AND c.source IN ('ics','pdf_url','rss') THEN 'approval' "
            . "WHEN c.status = 'awaiting_approval' AND {$unknown} THEN 'unknown_senders' "
            . "WHEN c.status = 'awaiting_approval' AND c.confidence < {$threshold} THEN 'low_confidence' "
            . "WHEN c.status = 'awaiting_approval' THEN 'approval' ELSE 'failed' END";
    }

    /** @param array<string, mixed> $fields */
    private static function put(array &$fields, string $key, int $value): void
    {
        if ($value > 0) {
            $fields[$key] = $value;
        } else {
            unset($fields[$key]);
        }
    }

    private static function role(bool $reviewer): string
    {
        return $reviewer ? 'reviewer' : 'dean';
    }

    private static function positive(int $id): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException('The candidate ID must be positive.');
        }

        return $id;
    }

    /** @param array<string, mixed> $details */
    private function audit(string $actor, string $action, int $id, array $details, string $now): void
    {
        $inserted = $this->execute($this->database->prepare(
            "INSERT INTO {$this->audit} (actor, action, subject_type, subject_id, details, created_at, updated_at)"
            . ' VALUES (%s, %s, %s, %d, %s, %s, %s)',
            $actor, $action, 'event_candidate', $id,
            json_encode($details, JSON_THROW_ON_ERROR), $now, $now
        ));
        if ($inserted !== 1) {
            throw new RuntimeException('The review audit record could not be saved.');
        }
    }

    private function timestamp(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->execute('START TRANSACTION');
        try {
            $result = $work();
            $this->execute('COMMIT');

            return $result;
        } catch (Throwable $failure) {
            $this->rollback($failure);
            throw $failure;
        }
    }

    /** @param list<int|string> $args */
    private function prepared(string $query, array $args): string
    {
        return $args === [] ? $query : $this->database->prepare($query, ...$args);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $query): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The review queue could not be read: ' . $this->database->lastError());
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    private function row(string $query): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($query);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The review item could not be read: ' . $this->database->lastError());
        }
        return $row;
    }

    private function execute(string $query): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($query);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The review decision could not be saved: ' . $this->database->lastError());
        }
        return $result;
    }

    private function rollback(Throwable $failure): void
    {
        try {
            $this->execute('ROLLBACK');
        } catch (Throwable) {
            throw new RuntimeException('Review rollback failed.', 0, $failure);
        }
    }
}
