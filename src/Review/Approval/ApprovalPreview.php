<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Parsing\UnparsedDateTimeCandidate;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Support\Text;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use DateTimeImmutable;
use DateTimeZone;

/** The event summary shared by approval emails, reminders and the emailed link pages. */
final class ApprovalPreview
{
    public const FIELDS = [
        'title' => 'Event', 'event_date' => 'Date', 'event_time' => 'Time',
        'venue' => 'Venue', 'event_type' => 'Event type', 'description' => 'Description',
    ];

    public static function date(string $value, string $format = 'j F Y'): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Africa/Johannesburg'));
        return $date !== false && $date->format('Y-m-d') === $value ? $date->format($format) : $value;
    }

    public static function editDate(string $value): string
    {
        return self::date($value, 'd/m/Y');
    }

    /** Bounds hostile text to 1000 bytes without splitting a UTF-8 character. */
    public static function shorten(string $value): string
    {
        if (strlen($value) <= 1000) {
            return $value;
        }
        $value = substr($value, 0, 1000);
        while ($value !== '' && preg_match('//u', $value) !== 1) {
            $value = substr($value, 0, -1);
        }
        return $value . '...';
    }

    /**
     * "Parish: …" then one "Label: value" line per filled field, in FIELDS order; ADR 0032: a field the AI
     * filled in is labelled so in every approval email, reminder and link page.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $only field keys to include; all when empty
     * @return list<string>
     */
    public static function lines(array $fields, mixed $parishName, array $only = []): array
    {
        $lines = is_string($parishName) && $parishName !== '' ? ['Parish: ' . $parishName] : [];
        $ai = AiFilledFields::of($fields);
        foreach (self::FIELDS as $key => $label) {
            if (($only === [] || in_array($key, $only, true))
                && is_string($fields[$key] ?? null) && trim($fields[$key]) !== '') {
                $lines[] = $label . (in_array($key, $ai, true) ? ' (filled in by AI, please check)' : '') . ': '
                    . self::shorten($key === 'event_date' ? self::date($fields[$key]) : $fields[$key]);
            }
        }
        return $lines;
    }

    /**
     * #170, #226: "Submitted by: address (display name)", the same in every approval email, reminder and link
     * page. Both come from a message header: identity only, never evidence that the sender is verified.
     */
    public static function submittedBy(mixed $address, mixed $name): string
    {
        return 'Submitted by: ' . self::displayAddress($address) . ' (' . self::displayName($name, $address) . ')';
    }

    /** A header we did not write: bounded, one line, and "no name supplied" rather than a trust-laden "Unknown". */
    private static function displayName(mixed $name, mixed $address): string
    {
        $first = is_string($name) && trim($name) !== '' ? (Text::lines(self::shorten($name))[0] ?? '') : '';
        // Intake stores the address as the name when an address-only header has no display name.
        $repeatsAddress = is_string($address) && trim($address) !== '' && strcasecmp($first, trim($address)) === 0;
        return $first === '' || $repeatsAddress ? 'no name supplied' : self::shorten($first);
    }

    /** Lowercased when valid; an invalid address is shown as it arrived, since it is evidence. */
    private static function displayAddress(mixed $address): string
    {
        $parsed = is_string($address) ? trim($address) : '';
        if ($parsed === '') {
            return 'Unknown';
        }
        return filter_var($parsed, FILTER_VALIDATE_EMAIL) === false ? $parsed : strtolower($parsed);
    }

    /** @return list<mixed> the candidate's decoded notes */
    public static function notes(mixed $json): array
    {
        $notes = json_decode((string) ($json ?? '[]'), true);
        return is_array($notes) ? array_values($notes) : [];
    }

    /**
     * #167: an unreadable date or time, said in words (never as the reason token), so the
     * one-press approve link cannot publish it unseen.
     *
     * @param list<mixed> $notes
     * @return list<string>
     */
    public static function unreadable(array $notes): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $note): ?string => is_string($note) ? UnparsedDateTimeCandidate::describe($note) : null,
            $notes
        )));
    }

    /**
     * @param bool $newEvent false for a match to a published event (a change, cancellation or duplicate): the
     *        Approve and Edit handlers refuse those, so only Reject is offered
     * @return array<string, string> Approve, Reject and Edit links for one approver
     */
    public static function links(ActionTokenService $tokens, int $candidateId, string $email, bool $newEvent = true): array
    {
        $links = [];
        foreach (['Approve' => ActionTokenPurpose::APPROVE_EVENT, 'Reject' => ActionTokenPurpose::REJECT_EVENT,
            'Edit' => ActionTokenPurpose::EDIT] as $label => $purpose) {
            if (! $newEvent && $purpose !== ActionTokenPurpose::REJECT_EVENT) {
                continue;
            }
            $links[$label] = ActionTokenEndpoint::urlForToken(
                $tokens->issue(new ActionTokenBinding($purpose, 'event_candidate', $candidateId, $email))->token()
            );
        }
        return $links;
    }

    /**
     * @param list<string> $lines
     * @param array<string, string> $links
     * @return array{0: string, 1: string} text and HTML for one event
     */
    public static function section(string $title, array $lines, array $links): array
    {
        $text = implode("\n", $lines) . "\n";
        $html = '<h2>' . esc_html($title) . '</h2>';
        foreach ($lines as $line) {
            $html .= '<p>' . esc_html($line) . '</p>';
        }
        foreach ($links as $label => $url) {
            $text .= $label . ': ' . $url . "\n";
            $html .= '<p><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></p>';
        }
        return [$text, $html];
    }
}
