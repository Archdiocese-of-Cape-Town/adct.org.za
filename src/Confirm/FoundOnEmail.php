<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Sources\FoundItems;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use Closure;
use InvalidArgumentException;

/**
 * ADR 0033: "found on X, publish?" to the parish's contact. Yes is the usual Confirm link (it counts as the
 * parish's confirmation; a dean or reviewer still approves), No is the usual Deny link. Everything shown came
 * from the web, so it is escaped text; the page address is shown, never linked.
 */
final class FoundOnEmail
{
    private const FIELDS = ['event_date' => 'Date', 'event_time' => 'Time', 'venue' => 'Venue', 'description' => 'Description'];

    /** @var Closure(string): string */
    private Closure $linkFor;

    /** @param ?Closure(string): string $linkFor the URL for a token; defaults to the action token endpoint */
    public function __construct(private readonly ActionTokenService $tokens, ?Closure $linkFor = null)
    {
        $this->linkFor = $linkFor ?? ActionTokenEndpoint::urlForToken(...);
    }

    /** @param non-empty-list<array{id: int, fields: array<string, mixed>, link: string}> $found */
    public function compose(string $recipient, Source $source, array $found): OutboundEmail
    {
        if ($found === []) {
            throw new InvalidArgumentException('A "found on" email needs at least one event.');
        }
        $site = FoundItems::siteLabel($source->identifier);
        $intro = sprintf(
            'We found %s on %s. Should we publish %s on the Archdiocese of Cape Town website? Yes sends %s to your dean or the archdiocese for approval; No means it is not published. If you do nothing, nothing is published.',
            count($found) === 1 ? 'this event' : count($found) . ' events',
            $site,
            count($found) === 1 ? 'it' : 'them',
            count($found) === 1 ? 'it' : 'each one'
        );
        $why = 'You received this because you are a verified contact of the parish and the archdiocese watches ' . $source->identifier . ' for events.';
        $html = ['<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body style="font-family:Arial,Helvetica,sans-serif;color:#263238;">',
            '<h1 style="font-size:22px;color:#17324d;">Found on ' . self::e($site) . ': publish it?</h1>', '<p>' . self::e($intro) . '</p>'];
        $text = ['Found on ' . $site . ': publish it?', '', $intro, ''];
        foreach ($found as $index => $item) {
            $title = 'Event ' . ($index + 1) . ': ' . self::value($item['fields']['title'] ?? null, 200);
            $yes = $this->link(ActionTokenPurpose::CONFIRM, $item['id'], $recipient);
            $no = $this->link(ActionTokenPurpose::DENY, $item['id'], $recipient);
            $html[] = '<h2 style="font-size:18px;color:#17324d;">' . self::e($title) . '</h2><ul>';
            $text[] = $title;
            foreach (self::FIELDS as $key => $label) {
                $value = self::value($item['fields'][$key] ?? null, $key === 'description' ? 600 : 200);
                $html[] = '<li>' . self::e($label . ': ' . $value) . '</li>';
                $text[] = $label . ': ' . $value;
            }
            if ($item['link'] !== '') {
                $html[] = '<li>' . self::e('Seen at: ' . $item['link']) . '</li>';
                $text[] = 'Seen at: ' . $item['link'];
            }
            $html[] = '</ul><p><a href="' . self::e($yes) . '" style="display:inline-block;padding:10px 16px;background:#285d3c;color:#fff;text-decoration:none;">Yes, publish</a> '
                . '<a href="' . self::e($no) . '" style="display:inline-block;padding:10px 16px;background:#7a3030;color:#fff;text-decoration:none;">No</a></p>';
            array_push($text, 'Yes, publish: ' . $yes, 'No: ' . $no, '');
        }
        $html[] = '<p style="font-size:12px;color:#46525c;">' . self::e($why) . ' Questions: events@adct.org.za.</p></body></html>';
        array_push($text, $why, 'Questions: events@adct.org.za.');

        return new OutboundEmail(
            $recipient,
            'Found on ' . mb_substr($site, 0, 150) . ': publish it? — Archdiocese of Cape Town',
            implode("\n", $html),
            implode("\n", $text),
            MailPriority::REMINDER_OR_DIGEST,
            self::groupKey($source->id, $found[0]['id'])
        );
    }

    /** One key per poll's question: the source and its first new candidate. */
    public static function groupKey(int $sourceId, int $firstCandidateId): string
    {
        return 'found-on:' . $sourceId . ':' . $firstCandidateId;
    }

    private function link(ActionTokenPurpose $purpose, int $candidateId, string $recipient): string
    {
        return ($this->linkFor)($this->tokens->issue(new ActionTokenBinding($purpose, 'event_candidate', $candidateId, $recipient))->token());
    }

    private static function value(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';

        return $value === '' ? 'Not given' : (mb_strlen($value) > $max ? mb_substr($value, 0, $max) . '…' : $value);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
