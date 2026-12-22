<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Feeds;

use ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Core\Sources\FeedEvent;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Infra\Http\HttpClient;
use ADCT\ParishIntake\Infra\Http\HttpResponse;
use ADCT\ParishIntake\Intake\Feeds\FeedStore;
use ADCT\ParishIntake\Intake\Pdf\PrinsFrankPdfTextExtractor;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Answers reads by the first matching SQL fragment, records writes with arguments inlined, and counts inserts. */
final class FeedDatabase extends DatabaseConnection
{
    /** @var array<string, array<string, mixed>|null> */
    public array $rows = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $results = [];
    /** @var list<string> */
    public array $writes = [];
    /** @var list<string> */
    public array $reads = [];
    /** @var array<string, int> rows affected by an UPDATE whose SQL contains the fragment (default 1) */
    public array $affected = [];
    private int $nextId = 100;

    public function __construct()
    {
    }

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return (string) preg_replace_callback('/%[sdf]/', static function (array $match) use (&$arguments): string {
            $value = array_shift($arguments);

            return $match[0] === '%s' ? "'" . addslashes((string) $value) . "'" : (string) $value;
        }, $query);
    }

    public function getRow(string $query): ?array
    {
        $this->reads[] = $query;
        foreach ($this->rows as $fragment => $row) {
            if (str_contains($query, $fragment)) {
                return $row;
            }
        }

        return null;
    }

    public function getResults(string $query): array
    {
        $this->reads[] = $query;
        foreach ($this->results as $fragment => $rows) {
            if (str_contains($query, $fragment)) {
                return $rows;
            }
        }

        return [];
    }

    public function query(string $query): int|false
    {
        $this->writes[] = $query;
        if (str_starts_with($query, 'INSERT')) {
            ++$this->nextId;
        }
        foreach ($this->affected as $fragment => $count) {
            if (str_contains($query, $fragment)) {
                return $count;
            }
        }

        return 1;
    }

    /** @return list<string> */
    public function writesLike(string $prefix): array
    {
        return array_values(array_filter($this->writes, static fn (string $sql): bool => str_starts_with($sql, $prefix)));
    }

    public function insertId(): int
    {
        return $this->nextId;
    }

    public function escapeLike(string $text): string
    {
        return $text;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return '';
    }
}

/** Replies from a queue; records each request. */
final class FakeFeedHttp extends HttpClient
{
    /** @var list<array{url: string, headers: array<string, string>, max: int}> */
    public array $requests = [];

    /** @param list<HttpResponse|RuntimeException> $replies */
    public function __construct(public array $replies)
    {
    }

    public function get(string $url, array $headers, int $timeout, int $maxBytes): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'max' => $maxBytes];
        $reply = array_shift($this->replies) ?? throw new RuntimeException('No reply queued.');
        if ($reply instanceof RuntimeException) {
            throw $reply;
        }

        return $reply;
    }
}

/** Items preset, calls recorded. */
final class RecordingFeedStore extends FeedStore
{
    /** @var list<array{key: string, event: ?FeedEvent, action: string, kind: string, approve: bool}> */
    public array $applied = [];
    /** @var list<array{rows: list<array<string, mixed>>, hash: string}> */
    public array $pdf = [];

    /** @param array<string, array<string, mixed>> $items */
    public function __construct(public array $items = [])
    {
    }

    /** @var list<array{keys: list<string>, includeLive: bool}> */
    public array $lookups = [];

    public function items(int $sourceId, array $keys = [], bool $includeLive = false): array
    {
        $this->lookups[] = ['keys' => $keys, 'includeLive' => $includeLive];

        return $this->items;
    }

    public function apply(Source $source, string $key, ?FeedEvent $event, ?array $item, string $action, string $kind, string $now, bool $approve = false): ?int
    {
        $this->applied[] = ['key' => $key, 'event' => $event, 'action' => $action, 'kind' => $kind, 'approve' => $approve];

        return 500 + count($this->applied);
    }

    public function replacePdfCandidates(Source $source, array $rows, string $documentHash, string $now): array
    {
        $this->pdf[] = ['rows' => $rows, 'hash' => $documentHash];

        return array_keys($rows);
    }
}

final class FakePdfText extends PrinsFrankPdfTextExtractor
{
    public ?string $read = null;

    public function __construct(private readonly PdfExtractionResult $result)
    {
    }

    public function extract(string $absolutePath, PdfExtractionLimits $limits): PdfExtractionResult
    {
        $this->read = (string) file_get_contents($absolutePath);

        return $this->result;
    }
}

final class FeedClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-13 10:00:00', new DateTimeZone('Africa/Johannesburg'));
    }
}
