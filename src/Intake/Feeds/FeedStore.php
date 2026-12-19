<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\FeedSync;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use RuntimeException;
use Throwable;

/**
 * ADR 0031: the feed items of a source and the review candidates they produce. Every candidate is
 * `awaiting_approval` with `source` = the feed type, so it is decided like any other (ADR 0008).
 * Each item is written in its own transaction with its audit row.
 */
class FeedStore
{
    /** Undecided: still in the review queue and nobody has approved it. */
    private const OPEN = "c.status = 'awaiting_approval' AND c.decided_at IS NULL AND c.approved_by IS NULL";
    /**
     * Approved by a person (or a trusted feed) but not published: the publish failed or has not run. The review
     * queue files it under "failed" and a retry publishes it, so its item must not queue a second candidate.
     */
    private const PENDING_PUBLISH = "c.status IN ('approved', 'failed') OR (c.status = 'awaiting_approval' AND (c.approved_by IS NOT NULL OR c.decided_at IS NOT NULL))";
    /** Keys per query, so a calendar of thousands of events does not send one enormous statement. */
    private const KEY_CHUNK = 500;

    public function __construct(private readonly DatabaseConnection $database, private readonly AuditLogRepository $audit)
    {
    }

    /**
     * The source's items keyed by item_key, with whether their candidate is still open, whether it was approved
     * but is not published yet, and their live event. Items are looked up by the keys of the document being
     * synced, so a source with any number of old items still finds the ones in its feed; $includeLive adds every
     * item not yet gone, so one that vanished from the feed is found too.
     *
     * @param list<string> $keys item keys present in the feed document just read
     * @return array<string, array{id: int, content_hash: string, status: string, event_id: int|null, open: bool, pending: bool, candidate_id: int|null, last_start_at: string|null}>
     */
    public function items(int $sourceId, array $keys = [], bool $includeLive = false): array
    {
        $conditions = [];
        foreach (array_chunk(array_values(array_unique($keys)), self::KEY_CHUNK) as $chunk) {
            $conditions[] = [' AND i.item_key IN (' . implode(', ', array_fill(0, count($chunk), '%s')) . ')', $chunk];
        }
        if ($includeLive) {
            $conditions[] = [" AND i.status <> 'gone'", []];
        }
        $items = [];
        foreach ($conditions as [$where, $arguments]) {
            foreach ($this->rows($this->database->prepare(
                'SELECT i.id, i.item_key, i.content_hash, i.status, i.candidate_id, i.last_start_at, i.event_id,'
                . ' c.status AS candidate_status, c.match_event_id AS candidate_event, (' . self::OPEN . ') AS open,'
                . ' (' . self::PENDING_PUBLISH . ') AS pending, p.ID AS live_event'
                . ' FROM ' . $this->table('adct_pi_source_items') . ' i'
                . ' LEFT JOIN ' . $this->table('adct_pi_event_candidates') . ' c ON c.id = i.candidate_id'
                . ' LEFT JOIN ' . $this->table('posts') . " p ON p.ID = COALESCE(i.event_id, IF(c.status = 'published', c.match_event_id, NULL))"
                . " AND p.post_type = 'adct_event' AND p.post_status = 'publish'"
                . ' WHERE i.source_id = %d' . $where . ' ORDER BY i.id ASC',
                $sourceId,
                ...$arguments
            )) as $row) {
                $items[(string) $row['item_key']] = [
                    'id' => (int) $row['id'],
                    'content_hash' => (string) $row['content_hash'],
                    'status' => (string) $row['status'],
                    'event_id' => (int) ($row['live_event'] ?? 0) > 0 ? (int) $row['live_event'] : null,
                    'open' => (int) ($row['open'] ?? 0) === 1,
                    'pending' => (int) ($row['pending'] ?? 0) === 1,
                    'candidate_id' => (int) ($row['candidate_id'] ?? 0) > 0 ? (int) $row['candidate_id'] : null,
                    'last_start_at' => ($row['last_start_at'] ?? '') === '' ? null : (string) $row['last_start_at'],
                ];
            }
        }

        return $items;
    }

    /**
     * Applies one FeedSync decision. $event is null when the item vanished from the feed. $approve is the
     * publication authority's yes for a trusted feed's change; it never applies to a new event.
     *
     * @param array{id: int, content_hash: string, status: string, event_id: int|null, open: bool, pending?: bool, candidate_id: int|null, last_start_at: string|null}|null $item
     * @return int|null the candidate created or revised, if any
     */
    public function apply(Source $source, string $key, ?FeedEvent $event, ?array $item, string $action, string $kind, string $now, bool $approve = false): ?int
    {
        if ($action === FeedSync::TOUCH || $action === FeedSync::HOLD) {
            return null;
        }
        $this->execute('START TRANSACTION');
        try {
            $candidateId = $item['candidate_id'] ?? null;
            $approve = $approve && $kind !== 'new';
            if ($action === FeedSync::CREATE || $action === FeedSync::REVISE) {
                [$fields, $recurrence, $notes] = $this->content($event, $item, $kind);
                $values = [
                    'fields' => self::json($fields), 'recurrence' => $recurrence === [] ? null : self::json($recurrence),
                    'notes' => self::json($notes), 'match_kind' => $kind,
                    'match_event_id' => $kind === 'new' ? null : $item['event_id'],
                ] + ($approve ? ['approved_by' => $source->actor(), 'approved_at' => $now, 'approved_via' => 'contact_change'] : []);
                $revised = $action === FeedSync::REVISE && $candidateId !== null && $this->revise($candidateId, $values, $now);
                if (! $revised) {
                    $candidateId = $this->insert($source, $values, $now);
                }
            } elseif ($action === FeedSync::WITHDRAW && $candidateId !== null) {
                $this->expire($candidateId, 'removed_from_feed', $now);
            }
            $this->saveItem($source->id, $key, $event, $item, $candidateId, $now);
            if ($candidateId !== null && $action !== FeedSync::FORGET) {
                $this->audit->write($source->actor(), AuditAction::FEED_ITEM_RECEIVED, AuditSubjectType::EVENT_CANDIDATE, $candidateId, [
                    'source_id' => $source->id, 'action' => $action, 'kind' => $kind, 'uid' => $event?->uid,
                    'approved_via' => $approve ? 'contact_change' : null,
                ]);
            }
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->database->query('ROLLBACK');
            throw $failure;
        }

        return in_array($action, [FeedSync::CREATE, FeedSync::REVISE], true) ? $candidateId : null;
    }

    /**
     * A new version of a PDF source: its still-open candidates expire and the new parse replaces them,
     * except events already decided on from an earlier version.
     *
     * @param list<array<string, mixed>> $rows from EventCandidateStore::candidateRows()
     * @return list<int>
     */
    public function replacePdfCandidates(Source $source, array $rows, string $documentHash, string $now): array
    {
        $this->execute('START TRANSACTION');
        try {
            foreach ($this->rows($this->database->prepare(
                'SELECT c.id FROM ' . $this->table('adct_pi_event_candidates') . ' c WHERE c.source_id = %d AND ' . self::OPEN . ' ORDER BY c.id ASC LIMIT 500',
                $source->id
            )) as $row) {
                $this->expire((int) $row['id'], 'superseded_by_new_pdf', $now);
            }
            // Events a person already decided on in an earlier version are not asked about again.
            $decided = [];
            foreach ($this->rows($this->database->prepare(
                'SELECT d.fields FROM ' . $this->table('adct_pi_event_candidates') . " d WHERE d.source_id = %d"
                . " AND (d.status IN ('published', 'rejected') OR d.approved_by IS NOT NULL) ORDER BY d.id DESC LIMIT 2000",
                $source->id
            )) as $row) {
                $fields = json_decode((string) ($row['fields'] ?? ''), true);
                $decided[FeedSync::pdfFingerprint(is_array($fields) ? $fields : [])] = true;
            }
            $ids = [];
            foreach ($rows as $row) {
                $fields = json_decode((string) ($row['fields'] ?? ''), true);
                if (isset($decided[FeedSync::pdfFingerprint(is_array($fields) ? $fields : [])])) {
                    continue;
                }
                unset($row['block_index']);
                $row['parish_id'] ??= $source->parishId;
                $id = $this->insert($source, $row + ['match_kind' => 'new'], $now);
                $this->audit->write($source->actor(), AuditAction::FEED_ITEM_RECEIVED, AuditSubjectType::EVENT_CANDIDATE, $id, [
                    'source_id' => $source->id, 'action' => FeedSync::CREATE, 'kind' => 'new', 'document_sha256' => $documentHash,
                ]);
                $ids[] = $id;
            }
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->database->query('ROLLBACK');
            throw $failure;
        }

        return $ids;
    }

    /**
     * ADR 0033: the parish's queued and published events from every source, in the shape EventNoticeMatcher
     * reads, so a web feed item that repeats one is linked rather than queued again.
     *
     * @return list<array{id: int, parish_id: int, fields: array<string, mixed>, recurrence: array<string, mixed>, event_id: int|null}>
     */
    public function matchRows(int $parishId): array
    {
        $existing = [];
        foreach ($this->rows($this->database->prepare(
            'SELECT c.id, c.parish_id, c.fields, c.recurrence, c.status, p.ID AS live_event FROM ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' LEFT JOIN ' . $this->table('posts') . " p ON p.ID = c.match_event_id AND c.status = 'published'"
            . " AND p.post_type = 'adct_event' AND p.post_status = 'publish'"
            . " WHERE c.parish_id = %d AND c.status IN ('draft', 'awaiting_approval', 'approved', 'published')"
            . " AND (c.status <> 'published' OR p.ID IS NOT NULL) ORDER BY c.id DESC LIMIT 200",
            $parishId
        )) as $row) {
            $fields = json_decode((string) ($row['fields'] ?? ''), true);
            $recurrence = json_decode((string) ($row['recurrence'] ?? ''), true);
            if (is_array($fields)) {
                $existing[] = [
                    'id' => (int) $row['id'], 'parish_id' => (int) $row['parish_id'], 'fields' => $fields,
                    'recurrence' => is_array($recurrence) ? $recurrence : [],
                    'event_id' => (int) ($row['live_event'] ?? 0) > 0 ? (int) $row['live_event'] : null,
                ];
            }
        }

        return $existing;
    }

    /** ADR 0033: who is asked "found on X, publish?": the parish's most recently heard-from verified contact. */
    public function foundOnRecipient(int $parishId): ?string
    {
        $row = $this->row($this->database->prepare(
            'SELECT email FROM ' . $this->table('adct_pi_parish_contacts')
            . ' WHERE parish_id = %d AND trust = %s AND receives_reminders = 1 ORDER BY last_seen_at DESC, id ASC LIMIT 1',
            $parishId,
            'verified'
        ));

        return is_string($row['email'] ?? null) && $row['email'] !== '' ? $row['email'] : null;
    }

    /**
     * ADR 0033: one web feed item, in one transaction: its new candidates, the existing events it repeats
     * (linked and audited, not re-created) and the item row, so it is never read twice. With neither it is
     * remembered as skipped (too old, or no event found in it).
     *
     * @param array{key: string, title: string, link: string, text: string} $item
     * @param list<array<string, mixed>> $rows candidate values to insert
     * @param list<array{candidate_id: int|null, event_id: int|null}> $links
     * @return list<int> the new candidates
     */
    public function addFoundItem(Source $source, array $item, array $rows, array $links, string $now): array
    {
        $this->execute('START TRANSACTION');
        try {
            $ids = [];
            foreach ($rows as $row) {
                $id = $this->insert($source, $row, $now);
                $this->audit->write($source->actor(), AuditAction::FEED_ITEM_RECEIVED, AuditSubjectType::EVENT_CANDIDATE, $id, [
                    'source_id' => $source->id, 'action' => FeedSync::CREATE, 'kind' => $row['match_kind'] ?? 'new',
                    'status' => $row['status'] ?? 'draft', 'link' => $item['link'],
                ]);
                $ids[] = $id;
            }
            foreach ($links as $link) {
                $this->audit->write(
                    $source->actor(),
                    AuditAction::FEED_ITEM_LINKED,
                    $link['candidate_id'] !== null ? AuditSubjectType::EVENT_CANDIDATE : AuditSubjectType::EVENT,
                    (int) ($link['candidate_id'] ?? $link['event_id']),
                    ['source_id' => $source->id, 'link' => $item['link'], 'title' => $item['title']]
                );
            }
            $first = $links[0] ?? ['candidate_id' => null, 'event_id' => null];
            $this->execute($this->database->prepare(
                'INSERT INTO ' . $this->table('adct_pi_source_items')
                . ' (source_id, item_key, uid, content_hash, sequence, status, candidate_id, event_id, last_seen_at, created_at, updated_at)'
                . ' VALUES (%d, %s, %s, %s, 0, %s, NULLIF(%d, 0), NULLIF(%d, 0), %s, %s, %s)',
                $source->id, $item['key'], mb_substr($item['link'], 0, 191), hash('sha256', $item['title'] . "\n" . $item['text']),
                $ids !== [] ? 'active' : ($links !== [] ? 'linked' : 'skipped'),
                $ids[0] ?? (int) $first['candidate_id'], (int) $first['event_id'], $now, $now, $now
            ));
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->database->query('ROLLBACK');
            throw $failure;
        }

        return $ids;
    }

    /**
     * ADR 0033: drafts nobody could be asked about after all (the email was not queued) go to review as they are.
     *
     * @param list<int> $ids
     */
    public function releaseFound(Source $source, array $ids, string $now): void
    {
        foreach ($ids as $id) {
            if ($this->execute($this->database->prepare(
                'UPDATE ' . $this->table('adct_pi_event_candidates') . ' SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
                'awaiting_approval', $now, $id, 'draft'
            )) === 1) {
                $this->audit->write($source->actor(), AuditAction::FEED_ITEM_RECEIVED, AuditSubjectType::EVENT_CANDIDATE, $id, [
                    'source_id' => $source->id, 'action' => 'released', 'reason' => 'found_on_email_not_queued',
                ]);
            }
        }
    }

    /**
     * ADR 0033: a "found on X" question nobody answered before its links expired ends the item, like an
     * unanswered email confirmation (ADR 0029). At most 50 per poll.
     */
    public function expireUnansweredFound(Source $source, string $cutoff, string $now): int
    {
        $expired = 0;
        foreach ($this->rows($this->database->prepare(
            'SELECT c.id FROM ' . $this->table('adct_pi_event_candidates') . ' c'
            . ' WHERE c.source_id = %d AND c.status = %s AND c.message_id IS NULL AND c.created_at < %s ORDER BY c.id ASC LIMIT 50',
            $source->id, 'draft', $cutoff
        )) as $row) {
            $id = (int) $row['id'];
            if ($this->execute($this->database->prepare(
                'UPDATE ' . $this->table('adct_pi_event_candidates')
                . ' SET status = %s, decided_by = %s, decided_at = %s, decision_note = %s, updated_at = %s WHERE id = %d AND status = %s',
                'expired', 'system', $now, 'confirmation_expired', $now, $id, 'draft'
            )) === 1) {
                $this->audit->write('system', AuditAction::CONFIRMATION_EXPIRED, AuditSubjectType::EVENT_CANDIDATE, $id, ['source_id' => $source->id]);
                ++$expired;
            }
        }

        return $expired;
    }

    /**
     * The candidate's fields: the feed's, or for a vanished event the last ones we queued, marked cancelled.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}
     */
    private function content(?FeedEvent $event, ?array $item, string $kind): array
    {
        if ($event !== null) {
            $fields = $event->fields;
            $recurrence = $event->recurrence;
            $notes = $event->notes;
        } else {
            $row = $this->row($this->database->prepare(
                'SELECT fields, recurrence FROM ' . $this->table('adct_pi_event_candidates') . ' WHERE id = %d',
                (int) ($item['candidate_id'] ?? 0)
            )) ?? throw new RuntimeException('The feed item has no candidate to cancel from.');
            $fields = json_decode((string) $row['fields'], true, 32, JSON_THROW_ON_ERROR);
            $recurrence = $row['recurrence'] === null ? [] : json_decode((string) $row['recurrence'], true, 32, JSON_THROW_ON_ERROR);
            $notes = [];
        }
        if ($kind === 'cancellation') {
            $fields['status_flag'] = 'cancelled';
            $notes[] = $event === null ? 'This event was removed from the source calendar.' : 'The source calendar marks this event cancelled.';
        }
        $notes[] = 'From a calendar feed: check it before approving.';

        return [$fields, is_array($recurrence) ? $recurrence : [], $notes];
    }

    /** @param array<string, mixed> $values */
    private function insert(Source $source, array $values, string $now): int
    {
        $values += [
            'parish_id' => $source->parishId, 'confidence' => 1.0, 'parser_version' => $source->type . '-feed',
            'strategies' => '[]', 'notes' => '[]',
        ];
        $values += ['source' => $source->type, 'source_id' => $source->id, 'status' => 'awaiting_approval', 'created_at' => $now, 'updated_at' => $now];
        $columns = [];
        $placeholders = [];
        $arguments = [];
        foreach ($values as $column => $value) {
            if ($value === null) {
                continue;
            }
            $columns[] = $column;
            $placeholders[] = is_int($value) ? '%d' : (is_float($value) ? '%f' : '%s');
            $arguments[] = is_bool($value) ? (int) $value : $value;
        }
        $this->execute($this->database->prepare(
            'INSERT INTO ' . $this->table('adct_pi_event_candidates') . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            ...$arguments
        ));
        $id = $this->database->insertId();

        return $id > 0 ? $id : throw new RuntimeException('The feed candidate was not saved.');
    }

    /** @param array<string, mixed> $values */
    private function revise(int $candidateId, array $values, string $now): bool
    {
        $sets = ['updated_at = %s'];
        $arguments = [$now];
        foreach ($values as $column => $value) {
            $sets[] = $value === null ? "{$column} = NULL" : "{$column} = " . (is_int($value) ? '%d' : '%s');
            if ($value !== null) {
                $arguments[] = $value;
            }
        }
        $arguments[] = $candidateId;

        return $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_event_candidates') . ' c SET ' . implode(', ', $sets) . ' WHERE c.id = %d AND ' . self::OPEN,
            ...$arguments
        )) === 1;
    }

    private function expire(int $candidateId, string $note, string $now): void
    {
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_event_candidates') . ' c SET c.status = %s, c.decided_by = %s, c.decided_at = %s,'
            . ' c.decision_note = %s, c.updated_at = %s WHERE c.id = %d AND ' . self::OPEN,
            'expired', 'system', $now, $note, $now, $candidateId
        ));
    }

    /** @param array{id: int, event_id: int|null}|null $item */
    private function saveItem(int $sourceId, string $key, ?FeedEvent $event, ?array $item, ?int $candidateId, string $now): void
    {
        $status = $event === null ? 'gone' : ($event->cancelled ? 'cancelled' : 'active');
        $hash = $event?->contentHash() ?? '';
        $table = $this->table('adct_pi_source_items');
        $candidate = $candidateId === null ? 'NULL' : (string) $candidateId;
        $eventId = ($item['event_id'] ?? null) === null ? 'NULL' : (string) (int) $item['event_id'];
        $starts = $event?->lastEndUtc === null ? 'NULL' : "'" . $event->lastEndUtc . "'";
        if (preg_match("/\\A(NULL|'\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}')\\z/D", $starts) !== 1) {
            throw new RuntimeException('A feed item has an invalid start time.');
        }
        if ($item === null) {
            $this->execute($this->database->prepare(
                "INSERT INTO {$table} (source_id, item_key, uid, content_hash, sequence, last_start_at, status, candidate_id, event_id, last_seen_at, created_at, updated_at)"
                . " VALUES (%d, %s, %s, %s, %d, {$starts}, %s, {$candidate}, NULL, %s, %s, %s)",
                $sourceId, $key, (string) $event?->uid, $hash, (int) $event?->sequence, $status, $now, $now, $now
            ));

            return;
        }
        $this->execute($this->database->prepare(
            "UPDATE {$table} SET status = %s, candidate_id = {$candidate}, event_id = {$eventId}, last_seen_at = %s, updated_at = %s"
            . ($event === null ? '' : ", content_hash = %s, sequence = %d, last_start_at = {$starts}") . ' WHERE id = %d',
            ...array_merge([$status, $now, $now], $event === null ? [] : [$hash, $event->sequence], [$item['id']])
        ));
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function table(string $suffix): string
    {
        return $this->database->prefix() . $suffix;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The feed items could not be read: ' . $this->database->lastError());
        }

        return array_values($rows);
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The feed items could not be read: ' . $this->database->lastError());
        }

        return $row;
    }

    private function execute(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The feed items could not be saved: ' . $this->database->lastError());
        }

        return (int) $result;
    }
}
