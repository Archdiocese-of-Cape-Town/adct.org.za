<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Sources;

/**
 * ADR 0031: what one feed item does to the review queue. A pure rule; the store applies it.
 * The answer is [action, kind]: action is one of the constants, kind is the candidate's match kind.
 */
final class FeedSync
{
    /** Nothing changed; only the item's last-seen time moves. */
    public const TOUCH = 'touch';
    /** A new candidate row: a new event, or a change or cancellation of one already published. */
    public const CREATE = 'create';
    /** The item's candidate is still undecided, so it is rewritten rather than queued twice. */
    public const REVISE = 'revise';
    /** The item's undecided new event was cancelled or removed in the feed, so its candidate expires. */
    public const WITHDRAW = 'withdraw';
    /**
     * The item's candidate was approved but is not published yet (the publish failed or is still to run). A change
     * waits for it, so the item never queues a second candidate for an event that may go live later; the poll is
     * left unfinished so the change is looked at again.
     */
    public const HOLD = 'hold';
    /** Gone or cancelled with nothing to do (never published, or already in the past). */
    public const FORGET = 'forget';

    /**
     * @param array{content_hash: string, status: string, event_id: int|null, open: bool, pending?: bool}|null $item the stored item (pending: its candidate is approved but unpublished)
     * @param bool $upcoming whether the item's last occurrence is still ahead (not over yet) (read when it vanished or was cancelled)
     * @return array{0: string, 1: string}
     */
    public static function decide(?FeedEvent $event, ?array $item, bool $upcoming = true): array
    {
        $ends = $event === null || $event->cancelled;
        if ($item === null) {
            return $ends ? [self::FORGET, 'new'] : [self::CREATE, 'new'];
        }
        if ($event !== null && $item['status'] !== 'gone' && $item['content_hash'] === $event->contentHash()) {
            return [self::TOUCH, ''];
        }
        if ($event === null && $item['status'] === 'gone') {
            return [self::TOUCH, ''];
        }
        if ($item['pending'] ?? false) {
            return [self::HOLD, ''];
        }
        $eventId = $item['event_id'];
        if ($eventId === null) {
            if ($item['open']) {
                return $ends ? [self::WITHDRAW, 'new'] : [self::REVISE, 'new'];
            }

            return $ends ? [self::FORGET, 'new'] : [self::CREATE, 'new'];
        }
        if ($ends && ! $upcoming) {
            return [self::FORGET, 'cancellation'];
        }
        $kind = $ends ? 'cancellation' : 'update';

        return [$item['open'] ? self::REVISE : self::CREATE, $kind];
    }

    /**
     * A PDF event's identity across versions of the file: title, date and time. A new version does not
     * re-queue an event a person already decided on (published, approved or rejected).
     *
     * @param array<string, mixed> $fields
     */
    public static function pdfFingerprint(array $fields): string
    {
        $title = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) ($fields['title'] ?? ''))));

        return hash('sha256', $title . '|' . (string) ($fields['event_date'] ?? '') . '|' . (string) ($fields['event_time'] ?? ''));
    }
}
