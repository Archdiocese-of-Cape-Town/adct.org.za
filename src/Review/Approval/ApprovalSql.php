<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use DateTimeZone;
use RuntimeException;

/**
 * Checked reads and writes for the approval classes; each user holds `$database` and `$clock`.
 *
 * @property-read \ADCT\ParishIntake\Infra\Database\DatabaseConnection $database
 * @property-read \ADCT\ParishIntake\Core\Ports\ClockInterface $clock
 */
trait ApprovalSql
{
    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The approval database prefix is invalid.');
        }
        return '`' . $prefix . $suffix . '`';
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The approval database read failed.');
        }
        return array_values($rows);
    }

    /** @return array<string, mixed>|null */
    private function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The approval database read failed.');
        }
        return $row;
    }

    private function execute(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The approval database write failed.');
        }
        return $result;
    }

    private function utcNow(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed>|null the candidate a link names, optionally locked FOR UPDATE */
    private function candidate(ActionTokenBinding $binding, bool $lock = false): ?array
    {
        if ($binding->purpose !== $this->purpose() || $binding->subjectType !== 'event_candidate') {
            return null;
        }
        return $this->row($this->database->prepare(
            'SELECT * FROM ' . $this->table('adct_pi_event_candidates') . ' WHERE id = %d' . ($lock ? ' FOR UPDATE' : ''),
            $binding->subjectId
        ));
    }

    /** The mail queue group key of one reminder: unique per candidate and recipient, and what makes its links valid. */
    private static function reminderGroupKey(int $candidateId, string $email): string
    {
        return 'approval-reminder:' . $candidateId . ':' . substr(hash('sha256', $email), 0, 24);
    }

    /**
     * Whether the link's holder may still act: re-resolved live (ADR 0008), so an approver
     * removed from the deanery since the email cannot use it, and only while a mail that carried
     * their links actually went out: the approval notice, or the reminder (which can reach
     * recipients the notice never did, and candidates that never had a notice).
     *
     * @param array<string, mixed>|null $row
     */
    private function entitled(?array $row, ActionTokenBinding $binding): bool
    {
        if ($row === null || $this->role($row, $binding) === null) {
            return false;
        }
        $live = "('queued', 'sending', 'sent')";
        $queue = $this->table('adct_pi_mail_queue');
        $notice = $this->row($this->database->prepare(
            'SELECT q.id FROM ' . $this->table('adct_pi_approval_notices') . ' n'
            . " JOIN {$queue} q ON q.group_key = n.group_key AND q.recipient = n.recipient"
            . " WHERE n.candidate_id = %d AND n.recipient = %s AND q.status IN {$live} LIMIT 1",
            $binding->subjectId, $binding->email
        ));
        if ($notice !== null) {
            return true;
        }
        return $this->row($this->database->prepare(
            "SELECT q.id FROM {$queue} q WHERE q.recipient = %s AND q.group_key = %s AND q.status IN {$live} LIMIT 1",
            $binding->email, self::reminderGroupKey($binding->subjectId, $binding->email)
        )) !== null;
    }

    /** @param array<string, mixed> $row */
    private function role(array $row, ActionTokenBinding $binding): ?string
    {
        return $this->recipients->roleFor((int) ($row['parish_id'] ?? 0) ?: null, $binding->email);
    }

    /** @param array<string, mixed> $row */
    private function needsManualReview(array $row, array $fields): bool
    {
        return \ADCT\ParishIntake\Core\Matching\MatchReviewPolicy::requiresManualReview($fields)
            || ! empty($row['match_review_required'])
            || (int) ($row['matched_candidate_id'] ?? 0) > 0;
    }
}
