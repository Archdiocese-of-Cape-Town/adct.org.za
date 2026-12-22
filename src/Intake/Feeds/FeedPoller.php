<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Parsing\Input\Message;
use ADCT\ParishIntake\Core\Parsing\Pipeline;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\FeedSync;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Http\HttpClient;
use ADCT\ParishIntake\Intake\EventCandidateStore;
use ADCT\ParishIntake\Intake\Pdf\PrinsFrankPdfTextExtractor;
use ADCT\ParishIntake\Intake\SourceRepository;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use Closure;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Polls one calendar (ICS), PDF or web feed (RSS/Atom) source (ADR 0031, 0033): a bounded conditional GET,
 * then UID sync, a new parse, or new feed items. Everything lands in review (web feed items after the parish
 * is asked); nothing new is published. A trusted calendar's change to an event it created is put to the
 * publication authority (ADR 0023), which today always says review. Facebook and WhatsApp sources reach a
 * disabled adapter that says what is missing.
 * Throws RuntimeException with a message safe to show as the source's last error.
 */
class FeedPoller
{
    public const TIMEOUT_SECONDS = 15;
    public const ICS_MAX_BYTES = 2_097_152;
    public const PDF_MAX_BYTES = 15_728_640;
    public const RSS_MAX_BYTES = 2_097_152;
    /** Items written per poll; the rest wait for the next poll. */
    public const MAX_CHANGES = 200;

    /**
     * @param Closure(): Pipeline $pipeline
     * @param Closure(int): void $publish publishes an approved candidate (a trusted feed's allowed change)
     * @param list<FacebookPageAdapter|WhatsAppCloudAdapter> $channels registered but disabled (ADR 0033)
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly SourceRepository $sources,
        private readonly FeedStore $store,
        private readonly IcsFeedParser $ics,
        private readonly PrinsFrankPdfTextExtractor $pdf,
        private readonly EventCandidateStore $candidates,
        private readonly Closure $pipeline,
        private readonly PublicationAuthorityInterface $authority,
        private readonly Closure $publish,
        private readonly ClockInterface $clock,
        private readonly ?RssSync $rss = null,
        private readonly array $channels = []
    ) {
    }

    /** @return int candidates queued, revised or withdrawn (0 when the file had not changed) */
    public function poll(Source $source): int
    {
        if (! $source->isFeed()) {
            foreach ($this->channels as $channel) {
                if ($channel::TYPE === $source->type) {
                    return $channel->poll($source); // says what is not configured
                }
            }
            throw new RuntimeException('Only calendar, PDF and web feed sources are polled.');
        }
        $rss = $source->type === SourceType::RSS
            ? ($this->rss ?? throw new RuntimeException('Web feed sources are not set up on this site.'))
            : null;
        $rss?->expireUnanswered($source);
        $checkpoint = $this->sources->checkpoint($source->id);
        $headers = array_filter([
            'If-None-Match' => (string) ($checkpoint['etag'] ?? ''),
            'If-Modified-Since' => (string) ($checkpoint['last_modified'] ?? ''),
        ], static fn (string $value): bool => $value !== '');
        $max = match ($source->type) {
            SourceType::ICS => self::ICS_MAX_BYTES,
            SourceType::RSS => self::RSS_MAX_BYTES,
            default => self::PDF_MAX_BYTES,
        };
        $response = $this->http->get($source->identifier, $headers, self::TIMEOUT_SECONDS, $max);
        if ($response->status === 304) {
            return 0;
        }
        if ($response->status !== 200) {
            throw new RuntimeException('The server answered HTTP ' . $response->status . '.');
        }
        $hash = hash('sha256', $response->body);
        $changes = 0;
        $complete = true;
        if (($checkpoint['hash'] ?? '') !== $hash) {
            [$changes, $complete] = match ($source->type) {
                SourceType::ICS => $this->syncCalendar($source, $response->body),
                SourceType::RSS => $rss->sync($source, $response->body),
                default => [$this->readPdf($source, $response->body, $hash), true],
            };
        }
        // An unfinished sync keeps the old hash, so the next poll carries on where this one stopped.
        $this->sources->saveCheckpoint($source->id, [
            'etag' => $complete ? mb_substr($response->header('etag'), 0, 191) : '',
            'last_modified' => $complete ? mb_substr($response->header('last-modified'), 0, 64) : '',
            'hash' => $complete ? $hash : (string) ($checkpoint['hash'] ?? ''),
        ]);

        return $changes;
    }

    /** @return array{0: int, 1: bool} changes and whether every item was handled */
    private function syncCalendar(Source $source, string $body): array
    {
        $now = $this->clock->now();
        $parsed = $this->ics->parse($body, $now, $source->parishId);
        $items = $this->store->items($source->id, $parsed['keys'], true);
        $live = array_filter($items, static fn (array $item): bool => $item['status'] !== 'gone');
        // A feed that suddenly lists nothing is far more likely broken than empty, so nothing is cancelled.
        if ($parsed['keys'] === [] && $live !== []) {
            throw new RuntimeException('The calendar lists no events, so nothing was changed or cancelled.');
        }
        $nowUtc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $changes = 0;
        $writes = 0;
        $complete = true;
        $todo = [];
        foreach ($parsed['events'] as $event) {
            $todo[$event->key] = $event;
        }
        foreach (array_diff_key($items, array_flip($parsed['keys'])) as $key => $item) {
            $todo[$key] = null;
        }
        foreach ($todo as $key => $event) {
            $item = $items[$key] ?? null;
            // Still ahead: the item's last occurrence (the feed's own when it still lists it) is not over yet, so an
            // all-day or running event cancelled on its own day still asks for a cancellation.
            $last = $event !== null ? $event->lastEndUtc : ($item['last_start_at'] ?? null);
            $upcoming = $last === null || $last >= $nowUtc;
            [$action, $kind] = FeedSync::decide($event, $item, $upcoming);
            if ($action === FeedSync::TOUCH) {
                continue;
            }
            if ($action === FeedSync::HOLD) {
                $complete = false; // waits for its approved candidate to publish; the next poll looks again
                continue;
            }
            if ($writes >= self::MAX_CHANGES) {
                return [$changes, false];
            }
            $approve = $kind !== 'new' && $source->trusted && $this->allows($source, $item, $kind);
            $id = $this->store->apply($source, (string) $key, $event, $item, $action, $kind, $nowUtc, $approve);
            ++$writes;
            $changes += $action === FeedSync::FORGET ? 0 : 1;
            if ($approve && $id !== null) {
                try {
                    ($this->publish)($id);
                } catch (Throwable $failure) {
                    // It stays in the queue for a person; the feed itself has not failed.
                    error_log('[ADCT Parish Intake] A trusted feed change (candidate ' . $id . ') was not published: ' . get_class($failure));
                }
            }
        }

        return [$changes, $complete];
    }

    /** ADR 0023: the shipped authority says no, so a trusted feed's changes are still reviewed. */
    private function allows(Source $source, ?array $item, string $kind): bool
    {
        return $this->authority->allowsContactChange(
            ['parish_id' => $source->parishId, 'match_kind' => $kind, 'match_event_id' => $item['event_id'] ?? null, 'source' => $source->type],
            $source->asSender()
        );
    }

    private function readPdf(Source $source, string $body, string $hash): int
    {
        if (! str_starts_with($body, '%PDF-')) {
            throw new RuntimeException('The address did not return a PDF file.');
        }
        $path = function_exists('wp_tempnam') ? wp_tempnam('adct-pi-source.pdf') : (string) tempnam(sys_get_temp_dir(), 'adct-pi');
        try {
            if ($path === '' || file_put_contents($path, $body) !== strlen($body)) {
                throw new RuntimeException('The PDF could not be saved for reading.');
            }
            $result = $this->pdf->extract($path, PdfExtractionLimits::defaults());
        } finally {
            if ($path !== '' && is_file($path)) {
                unlink($path);
            }
        }
        if ($result->status !== PdfExtractionResult::STATUS_EXTRACTED) {
            throw new RuntimeException($result->reason ?? 'The PDF text could not be read.');
        }
        $message = new Message(SourceType::PDF_URL, $source->identifier, '', '', 'PDF source ' . $source->id, $result->text);
        $rows = $this->candidates->candidateRows(($this->pipeline)()->parseAll($message));
        if ($rows === []) {
            // Not saved as read, so a corrected file is tried again; the pending events stay as they are.
            throw new RuntimeException('The PDF was read but no events were found in it.');
        }
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return count($this->store->replacePdfCandidates($source, $rows, $hash, $now));
    }
}
