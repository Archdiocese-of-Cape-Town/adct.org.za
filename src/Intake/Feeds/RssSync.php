<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Confirm\FoundOnEmail;
use ADCT\ParishIntake\Core\Matching\EventNoticeMatcher;
use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\Pipeline;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\FoundItems;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use Closure;
use DateTimeZone;
use Throwable;

/**
 * ADR 0033: a monitored website's RSS or Atom feed. New items (oldest first, PER_POLL a poll) go through the
 * normal parser. An event the parish already has queued or published, from any source, is linked, not
 * re-created. The rest become drafts and the parish's verified contact is asked "found on X, publish?";
 * their yes is the confirmation and an approver still decides. With nobody to ask they go straight to review.
 */
class RssSync
{
    /** Items parsed per poll; the rest wait for the next poll. */
    public const PER_POLL = 10;

    /** @param Closure(): Pipeline $pipeline */
    public function __construct(
        private readonly RssFeedReader $reader,
        private readonly FeedStore $store,
        private readonly EventCandidateStore $candidates,
        private readonly Closure $pipeline,
        private readonly FoundOnEmail $email,
        private readonly MailerInterface $mailer,
        private readonly ClockInterface $clock,
        private readonly EventNoticeMatcher $matcher = new EventNoticeMatcher(),
        private readonly DateTimeZone $timezone = new DateTimeZone('Africa/Johannesburg')
    ) {
    }

    /** @return array{0: int, 1: bool} candidates queued, and whether every new item was read */
    public function sync(Source $source, string $body): array
    {
        $now = $this->clock->now();
        $nowUtc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $today = $now->setTimezone($this->timezone)->format('Y-m-d');
        $feedItems = $this->reader->read($body, $source->identifier);
        $batch = FoundItems::batch($feedItems, $this->store->items($source->id, array_column($feedItems, 'key')), $now->getTimestamp(), self::PER_POLL);
        foreach ($batch['skip'] as $item) {
            $this->store->addFoundItem($source, $item, [], [], $nowUtc);
        }
        $recipient = $source->parishId === null ? null : $this->store->foundOnRecipient($source->parishId);
        $site = FoundItems::siteLabel($source->identifier);
        $asked = [];
        $queued = 0;
        foreach ($batch['take'] as $item) {
            // The post title is the subject, as an email's would be; the post text is the body.
            $message = new Message(SourceType::RSS, $item['link'] !== '' ? $item['link'] : $source->identifier, '', '', $item['title'], $item['text'] !== '' ? $item['text'] : $item['title']);
            $rows = [];
            $links = [];
            try {
                $parsed = $this->candidates->candidateRows(($this->pipeline)()->parseAll($message));
            } catch (Throwable $failure) {
                // One unreadable post must not stop the feed; it is remembered as skipped.
                error_log('[ADCT Parish Intake] A web feed item of source ' . $source->id . ' could not be parsed: ' . get_class($failure));
                $parsed = [];
            }
            foreach ($parsed as $row) {
                unset($row['block_index']);
                if (! FoundItems::isUpcomingEvent(json_decode((string) $row['fields'], true) ?: [], $today)) {
                    continue;
                }
                $row['parish_id'] ??= $source->parishId;
                $match = $row['parish_id'] === null ? null : $this->matcher->match([
                    'parish_id' => $row['parish_id'],
                    'fields' => json_decode((string) $row['fields'], true) ?: [],
                    'recurrence' => json_decode((string) ($row['recurrence'] ?? ''), true) ?: [],
                ], $this->store->matchRows($row['parish_id']));
                if (($match['kind'] ?? '') === 'duplicate') {
                    $links[] = ['candidate_id' => $match['candidate_id'], 'event_id' => $match['event_id']];
                    continue;
                }
                $row = EventCandidateRepository::withMatch($row, $match);
                $ask = $recipient !== null && $row['parish_id'] === $source->parishId;
                $notes = json_decode((string) $row['notes'], true) ?: [];
                $notes[] = 'Found on ' . $site . ($item['link'] !== '' ? ': ' . $item['link'] : '') . '.';
                if (! $ask) {
                    $notes[] = 'No verified parish contact could be asked, so nobody has confirmed it.';
                }
                $rows[] = ['notes' => json_encode($notes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'status' => $ask ? 'draft' : 'awaiting_approval'] + $row;
            }
            $ids = $this->store->addFoundItem($source, $item, $rows, $links, $nowUtc);
            $queued += count($ids);
            foreach ($ids as $index => $id) {
                if ($rows[$index]['status'] === 'draft') {
                    $asked[] = ['id' => $id, 'fields' => json_decode((string) $rows[$index]['fields'], true) ?: [], 'link' => $item['link']];
                }
            }
        }
        if ($asked !== [] && $recipient !== null) {
            try {
                $this->mailer->enqueue($this->email->compose($recipient, $source, $asked));
            } catch (Throwable $failure) {
                // Nobody can answer a question that was never sent, so the drafts go to review as they are.
                error_log('[ADCT Parish Intake] A "found on" email for source ' . $source->id . ' was not queued: ' . get_class($failure));
                $this->store->releaseFound($source, array_column($asked, 'id'), $nowUtc);
            }
        }

        return [$queued, ! $batch['more']];
    }

    /** Drafts whose question went unanswered until its links expired. */
    public function expireUnanswered(Source $source): int
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $cutoff = $now->modify('-' . ActionTokenPurpose::CONFIRM->defaultLifetimeSeconds() . ' seconds');

        return $this->store->expireUnansweredFound($source, $cutoff->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'));
    }
}
