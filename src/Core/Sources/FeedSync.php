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
    /** Gone or cancelled with nothing to do (never published, or already in the past). */
    public const FORGET = 'forget';

    /**
     * @param array{content_hash: string, status: string, event_id: int|null, open: bool}|null $item the stored item
     * @param bool $upcoming whether the stored item's next start is still ahead (only read for a vanished item)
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
        $eventId = $item['event_id'];
        if ($eventId === null) {
            if ($item['open']) {
                return $ends ? [self::WITHDRAW, 'new'] : [self::REVISE, 'new'];
            }

            return $ends ? [self::FORGET, 'new'] : [self::CREATE, 'new'];
        }
        if ($ends && ($event === null && ! $upcoming)) {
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
