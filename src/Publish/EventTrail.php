<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Publish\Events\EventPostType;
use RuntimeException;

/**
 * Checked SQL plus the event snapshot and change-trail row shared by publishing, revert and unpublish.
 * The using class holds $database (DatabaseConnectionInterface).
 */
trait EventTrail
{
    /** The post meta a snapshot records and a revert restores. */
    protected const SNAPSHOT_META = [
        'parish_id', 'venue_id', 'start_local', 'end_local', 'all_day', 'rrule',
        'exdates', 'rdates', 'featured', 'status_flag', 'source_candidate_id', 'contact',
    ];

    /** @return array<string, mixed>|null */
    protected function row(string $sql): ?array
    {
        $this->database->clearLastError();
        $row = $this->database->getRow($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('Database read failed: ' . $this->database->lastError());
        }
        return $row;
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('Database read failed: ' . $this->database->lastError());
        }
        return array_values(array_filter($rows, 'is_array'));
    }

    protected function exec(string $sql): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($sql);
        if ($result === false || $this->database->lastError() !== '') {
            throw new RuntimeException('Database write failed: ' . $this->database->lastError());
        }
        return $result;
    }

    protected function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The database prefix is invalid.');
        }
        return '`' . $prefix . $suffix . '`';
    }

    protected function lockEvent(int $eventId): bool
    {
        return $this->row($this->database->prepare(
            'SELECT ID FROM ' . $this->table('posts') . ' WHERE ID = %d FOR UPDATE',
            $eventId
        )) !== null;
    }

    /** @return array<string, mixed> post fields, terms, thumbnail and meta, as the trail records them */
    protected function snapshot(int $eventId): array
    {
        $post = get_post($eventId);
        if (! $post instanceof \WP_Post) {
            throw new RuntimeException('The event could not be read for change history.');
        }
        $meta = [];
        foreach (self::SNAPSHOT_META as $key) {
            $meta[$key] = get_post_meta($eventId, $key, true);
        }
        $terms = wp_get_object_terms($eventId, EventPostType::TAXONOMY, ['fields' => 'ids']);
        if (is_wp_error($terms) || ! is_array($terms)) {
            throw new RuntimeException('The event type could not be read for change history: '
                . (is_wp_error($terms) ? $terms->get_error_message() : 'invalid result'));
        }
        return [
            'title' => $post->post_title,
            'content' => $post->post_content,
            'excerpt' => $post->post_excerpt,
            'status' => $post->post_status,
            'event_type_term_ids' => array_map('intval', $terms),
            'featured_image_id' => get_post_thumbnail_id($eventId),
            'meta' => $meta,
        ];
    }

    protected function recordChange(int $eventId, ?int $candidateId, string $actor, string $kind, array $before, array $after, string $now): void
    {
        $this->exec($this->database->prepare(
            'INSERT INTO ' . $this->table('adct_pi_event_changes')
            . ' (event_id,candidate_id,actor,kind,before_payload,after_payload,created_at,updated_at)'
            . ' VALUES (%d,%d,%s,%s,%s,%s,%s,%s)',
            $eventId,
            $candidateId,
            $actor,
            $kind,
            json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $now,
            $now
        ));
    }
}
