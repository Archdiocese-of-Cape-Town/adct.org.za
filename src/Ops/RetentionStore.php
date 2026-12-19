<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The retention job's SQL and private-file removal.
 *
 * A message's file pointers are cleared and committed before its files are deleted, so a rolled-back
 * transaction never leaves rows pointing at deleted files. A delete that fails after the commit is
 * logged and queued in PENDING_OPTION for the next run.
 */
final class RetentionStore
{
    public const PENDING_OPTION = 'adct_pi_retention_pending_files';
    private const FILE_NAME = '/\A[a-f0-9]{64}\.(?:eml|pdf|jpg|png|webp|heic|heif)\z/D';
    /**
     * Bound to the %s placeholders after the two dates in expiredMessage(): the raw-path pattern, the three
     * terminal message statuses, the candidate statuses that are still live, then 'duplicate'.
     *
     * A candidate is live until it is published, rejected, expired or superseded. 'awaiting_approval' covers one
     * approved whose publish failed (approved_by set, still awaiting_approval); 'failed' and 'approved' are the
     * other retryable states. A 'duplicate' is live only while a reviewer can still see and decide it (see
     * ReviewQueueRepository::where()): an unchanged repeat of a published event is never listed and would
     * otherwise keep its message's files for ever.
     */
    private const EXPIRED_MESSAGE_ARGUMENTS = [
        '^[a-f0-9]{64}\\.eml$', 'parsed', 'ignored', 'skipped',
        'draft', 'awaiting_submitter', 'awaiting_approval', 'approved', 'failed',
        'duplicate',
    ];
    /** A duplicate the review queue lists: it points at another candidate, or a person must resolve the match. */
    private const REVIEWABLE_DUPLICATE = "c.status = %s AND c.approved_by IS NULL AND c.decided_at IS NULL AND CASE WHEN JSON_VALID(c.fields) THEN"
        . " (JSON_EXTRACT(c.fields, '\$.matched_candidate_id') > 0 OR JSON_UNQUOTE(JSON_EXTRACT(c.fields, '\$.match_review_required')) = 'true')"
        . ' ELSE 0 END';

    public function __construct(
        private DatabaseConnection $database,
        private PrivateStorage $storage
    ) {
    }

    /**
     * Up to $limit messages after $afterId whose files are past both the stored floor ($now) and the
     * configured age ($receivedCutoff), both UTC `Y-m-d H:i:s`.
     *
     * @return list<int>
     */
    public function expiredMessageIds(int $afterId, string $now, string $receivedCutoff, int $limit): array
    {
        return $this->ids($this->database->prepare(
            'SELECT m.id FROM ' . $this->table('inbound_messages') . ' m WHERE ' . $this->expiredMessage()
            . ' AND m.id > %d ORDER BY m.id ASC LIMIT %d',
            $now,
            $receivedCutoff,
            ...[...self::EXPIRED_MESSAGE_ARGUMENTS, $afterId, $limit]
        ));
    }

    /** Clears one message's raw file, body text and attachment files; false when it no longer qualifies. */
    public function removeMessageFiles(int $id, string $now, string $receivedCutoff): bool
    {
        $messages = $this->table('inbound_messages');
        $attachments = $this->table('attachments');
        $this->write('START TRANSACTION');

        try {
            $rows = $this->read($this->database->prepare(
                'SELECT m.raw_path FROM ' . $messages . ' m WHERE ' . $this->expiredMessage() . ' AND m.id = %d FOR UPDATE',
                $now,
                $receivedCutoff,
                ...[...self::EXPIRED_MESSAGE_ARGUMENTS, $id]
            ));

            if ($rows === []) {
                $this->write('COMMIT');

                return false;
            }

            $files = [(string) $rows[0]['raw_path']];

            foreach ($this->read($this->database->prepare(
                'SELECT storage_path FROM ' . $attachments . ' WHERE message_id = %d ORDER BY id ASC FOR UPDATE',
                $id
            )) as $attachment) {
                $files[] = (string) ($attachment['storage_path'] ?? '');
            }

            if ($this->write($this->database->prepare(
                'UPDATE ' . $messages . ' SET raw_path = NULL, body_text = NULL, updated_at = %s WHERE id = %d AND raw_path IS NOT NULL',
                $now,
                $id
            )) !== 1) {
                throw new RuntimeException('Retention cleanup could not clear the raw message pointer.');
            }

            $this->write($this->database->prepare(
                'UPDATE ' . $attachments . " SET storage_path = '', extracted_text = NULL, updated_at = %s WHERE message_id = %d",
                $now,
                $id
            ));
            $this->write('COMMIT');
        } catch (Throwable $failure) {
            try {
                $this->write('ROLLBACK');
            } catch (Throwable) {
                throw new RuntimeException('Retention cleanup failed and the database rollback failed.', 0, $failure);
            }

            throw $failure;
        }

        $failed = $this->deleteFiles(array_values(array_filter(
            $files,
            static fn (string $file): bool => preg_match(self::FILE_NAME, $file) === 1
        )));

        if ($failed !== []) {
            update_option(self::PENDING_OPTION, array_values(array_unique([...$this->pending(), ...$failed])), false);
        }

        return true;
    }

    /** Retries the file deletes that failed after an earlier commit. */
    public function retryPendingDeletes(): void
    {
        $pending = $this->pending();

        if ($pending !== []) {
            update_option(self::PENDING_OPTION, $this->deleteFiles($pending), false);
        }
    }

    /**
     * Up to $limit ids after $afterId whose $column is before ($strict) or at $cutoff.
     *
     * @return list<int>
     */
    public function expiredRowIds(string $table, string $column, bool $strict, string $cutoff, int $afterId, int $limit): array
    {
        return $this->ids($this->database->prepare(
            'SELECT id FROM ' . $this->table($table) . ' WHERE ' . self::identifier($column) . ($strict ? ' < ' : ' <= ')
            . '%s AND id > %d ORDER BY id ASC LIMIT %d',
            $cutoff,
            $afterId,
            $limit
        ));
    }

    /** @param list<int> $ids */
    public function deleteRows(string $table, array $ids): void
    {
        if ($ids !== []) {
            $this->write($this->database->prepare(
                'DELETE FROM ' . $this->table($table) . ' WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')',
                ...$ids
            ));
        }
    }

    /**
     * Deletes each file, logging a failure rather than stopping, and returns the names that failed.
     *
     * @param list<string> $files
     * @return list<string>
     */
    private function deleteFiles(array $files): array
    {
        $failed = [];

        foreach ($files as $file) {
            try {
                $this->storage->delete($file);
            } catch (Throwable $failure) {
                error_log('[ADCT Parish Intake] Retention could not delete a private file; it will be retried ('
                    . get_class($failure) . ': ' . $failure->getMessage() . ').');
                $failed[] = $file;
            }
        }

        return $failed;
    }

    /** @return list<string> */
    private function pending(): array
    {
        $pending = get_option(self::PENDING_OPTION, []);

        return is_array($pending) ? array_values(array_filter($pending, 'is_string')) : [];
    }

    /** Only terminal messages lose their files, and never while a candidate from them is still live. */
    private function expiredMessage(): string
    {
        return 'm.retention_until <= %s AND m.received_at <= %s AND m.raw_path IS NOT NULL AND m.raw_path REGEXP %s'
            . ' AND m.status IN (%s, %s, %s) AND NOT EXISTS (SELECT 1 FROM ' . $this->table('event_candidates')
            . ' c WHERE c.message_id = m.id AND (c.status IN (%s, %s, %s, %s, %s) OR (' . self::REVIEWABLE_DUPLICATE . ')))';
    }

    /** @return list<int> */
    private function ids(string $query): array
    {
        return array_values(array_filter(
            array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $this->read($query)),
            static fn (int $id): bool => $id > 0
        ));
    }

    /** @return list<array<string, mixed>> */
    private function read(string $query): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($query);

        if ($this->database->lastError() !== '') {
            throw new RuntimeException('Retention cleanup could not read from the database.');
        }

        return $rows;
    }

    private function write(string $query): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($query);

        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('Retention cleanup could not write to the database.');
        }

        return $result;
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();

        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The WordPress database prefix is invalid.');
        }

        return '`' . $prefix . 'adct_pi_' . self::identifier($suffix) . '`';
    }

    private static function identifier(string $name): string
    {
        if (preg_match('/\A[a-z_]+\z/D', $name) !== 1) {
            throw new InvalidArgumentException('The retention table or column name is invalid.');
        }

        return $name;
    }
}
