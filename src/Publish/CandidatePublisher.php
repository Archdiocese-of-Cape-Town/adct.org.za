<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use ADCT\ParishIntake\Core\Directory\SenderLookup;
use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Events\EventDetails;
use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Core\Events\NoticeOverlay;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use ADCT\ParishIntake\Core\Matching\MatchReviewPolicy;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Directory\ParishContactRepository;
use ADCT\ParishIntake\Intake\SourceRepository;
use DomainException;
use RuntimeException;
use Throwable;

/** Validates an approved candidate under the store's row lock and hands the store one Publication. */
final class CandidatePublisher
{
    /**
     * @param PublicationAuthorityInterface|null $authority ADR 0023 / #200: null refuses every contact change.
     * @param ParishContactRepository|null $contacts the live directory a contact change is re-checked against.
     * @param \Closure(int, int): void|null $published ADR 0037: told the candidate and event IDs after the commit; must not throw.
     * @param SourceRepository|null $sources the live registry a trusted feed's change is re-checked against (ADR 0031).
     */
    public function __construct(
        private PublicationStore $store,
        private EventValidator $validator,
        private ?PublicationAuthorityInterface $authority = null,
        private ?ParishContactRepository $contacts = null,
        private ?SourceRepository $sources = null,
        private ?\Closure $published = null
    ) {
    }

    public function publish(int $candidateId): int
    {
        if ($candidateId < 1) {
            throw new \InvalidArgumentException('A candidate ID must be positive.');
        }

        $eventId = $this->store->publish($candidateId, fn (array $row, ?array $live = null): Publication => $this->prepare($candidateId, $row, $live));
        if ($this->published !== null) {
            ($this->published)($candidateId, $eventId);
        }

        return $eventId;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $live the matched event's snapshot, read under its lock; the store
     *        prepares once without it (to learn the target) and again with it, so a notice about a live
     *        event overlays only what it stated (NoticeOverlay) instead of replacing the whole event.
     */
    private function prepare(int $id, array $row, ?array $live = null): Publication
    {
        if ((int) ($row['id'] ?? 0) !== $id) {
            throw new RuntimeException('The locked candidate does not match the requested ID.');
        }

        $status = $row['status'] ?? null;
        if (! in_array($status, ['awaiting_approval', 'approved', 'published'], true) || ! $this->mayPublish($row, $live)) {
            throw new DomainException('Publication requires a recorded dean, reviewer or self approval.');
        }

        $kind = $row['match_kind'] ?? null;
        if (! in_array($kind, ['new', 'update', 'cancellation', 'postponement'], true)) {
            throw new DomainException('The candidate has no publishable match kind.');
        }

        $eventId = $this->optionalId($row['match_event_id'] ?? null);
        if (($kind === 'new' && $eventId !== null && $status !== 'published')
            || ($kind !== 'new' && $eventId === null)
            || ($status === 'published' && $eventId === null)) {
            throw new DomainException('The candidate must target an existing event only for a change.');
        }

        $fields = $this->jsonObject($row['fields'] ?? null, 'fields');
        if (MatchReviewPolicy::requiresManualReview($fields)) {
            throw new DomainException('The candidate requires manual review of its match before publication.');
        }

        $recurrence = $this->jsonObject($row['recurrence'] ?? null, 'recurrence');
        // Portal changes already start from the live event (ADR 0028); every other source's notice may be partial.
        if ($live !== null && $kind !== 'new' && ($row['source'] ?? null) !== 'portal') {
            [$liveFields, $liveRecurrence] = CandidateFieldSet::fromEvent(
                is_string($live['title'] ?? null) ? $live['title'] : '',
                is_string($live['content'] ?? null) ? $live['content'] : '',
                is_array($live['meta'] ?? null) ? $live['meta'] : [],
                null
            );
            [$fields, $recurrence] = NoticeOverlay::apply($kind, $liveFields, $liveRecurrence, $fields, $recurrence);
        }
        $title = $fields['title'] ?? null;
        if (! is_string($title) || trim($title) === '') {
            throw new DomainException('The candidate needs a title before publication.');
        }

        $date = $this->text($fields, 'event_date');
        $time = $this->text($fields, 'event_time', '00:00');
        $contact = $fields['contact'] ?? [];
        if (is_string($contact)) {
            $contact = []; // Parser contact text is not a structured public contact record.
        }
        if (! is_array($contact)) {
            throw new DomainException('The candidate contact must be structured data.');
        }

        $result = $this->validator->validate(new EventDetails(
            $this->optionalId($fields['parish_id'] ?? $row['parish_id'] ?? null),
            $this->optionalId($fields['venue_id'] ?? null),
            $date . 'T' . $time,
            isset($fields['event_end_date']) || isset($fields['event_end_time'])
                ? $this->text($fields, 'event_end_date', $date) . 'T' . $this->text($fields, 'event_end_time', $time)
                : null,
            $this->boolean($fields, 'all_day', ! isset($fields['event_time'])),
            $this->text($recurrence, 'rrule', '') ?: null,
            $this->stringList($fields, 'exdates'),
            $this->stringList($fields, 'rdates'),
            $this->boolean($fields, 'featured', false),
            match ($kind) {
                'cancellation' => 'cancelled',
                'postponement' => 'postponed',
                default => $this->text($fields, 'status_flag', 'scheduled'),
            },
            $id,
            $contact
        ));
        if (! $result->isValid()) {
            throw new DomainException('The candidate event is invalid: ' . implode(' ', $result->errors));
        }

        $v = $result->values;
        $eventType = $this->text($fields, 'event_type');
        return new Publication(
            $id,
            $eventId,
            $kind,
            trim($row['approved_by']),
            trim($title),
            $this->text($fields, 'description', ''),
            new EventDetails(
                $v['parish_id'], $v['venue_id'], $v['start_local'], $v['end_local'], $v['all_day'], $v['rrule'],
                $v['exdates'], $v['rdates'], $v['featured'], $v['status_flag'], $id, $v['contact']
            ),
            $eventType === '' ? null : $eventType
        );
    }

    /**
     * A recorded dean/reviewer/self decision, or (#200) a contact change to an existing event that the
     * injected authority allows after a live directory lookup; the approved_via label alone proves nothing.
     * ADR 0032: a candidate whose title, date, time or venue the AI filled in never takes the authority's
     * route, whatever the authority says; a person has to approve it.
     *
     * The sender must hold the live event's own parish too, not only the candidate's: the event may have moved
     * to another parish since it was matched.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $live the locked event's snapshot, once the store has it
     */
    private function mayPublish(array $row, ?array $live): bool
    {
        $via = $row['approved_via'] ?? null;
        if (in_array($via, ['dean', 'reviewer', 'self'], true)) {
            return is_string($row['approved_by'] ?? null) && trim($row['approved_by']) !== ''
                && is_string($row['approved_at'] ?? null) && trim($row['approved_at']) !== '';
        }

        // The contact route only alters an event that already exists; it never creates one.
        $eventId = $row['match_event_id'] ?? null;
        $isChange = ($row['match_kind'] ?? null) !== 'new'
            && (is_int($eventId) ? $eventId > 0 : is_string($eventId) && preg_match('/^[1-9]\d*$/D', $eventId) === 1);

        $fields = json_decode(is_string($row['fields'] ?? null) ? $row['fields'] : '', true);

        if ($via !== 'contact_change' || $this->authority === null || $this->contacts === null || ! $isChange
            || ! is_array($fields) || AiFilledFields::keyFields($fields) !== []) {
            return false;
        }
        $sender = $this->resolveSender($row, $this->contacts);

        return $this->authority->allowsContactChange($row, $sender)
            && ($live === null || in_array((int) ($live['meta']['parish_id'] ?? 0), $sender->parishIds, true));
    }

    /**
     * approved_by resolved against the directory now, or for `source:<id>` against the source registry
     * (ADR 0031); any failure is UNKNOWN, which no authority accepts.
     */
    private function resolveSender(array $row, ParishContactRepository $contacts): SenderLookupResult
    {
        $email = is_string($row['approved_by'] ?? null) ? trim($row['approved_by']) : '';
        try {
            if (preg_match('/\Asource:([1-9]\d*)\z/D', $email, $match) === 1) {
                $source = $this->sources?->findSource((int) $match[1]);
                if ($source !== null && (int) ($row['source_id'] ?? 0) === $source->id) {
                    return $source->asSender();
                }
            } elseif ($email !== '') {
                return SenderLookup::fromRows($email, $contacts->findByEmail($email));
            }
        } catch (Throwable) {
        }
        return new SenderLookupResult('', SenderTrust::UNKNOWN, []);
    }

    /** @return array<string, mixed> */
    private function jsonObject(mixed $value, string $label): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (! is_string($value)) {
            throw new DomainException('The candidate ' . $label . ' must be JSON.');
        }
        if (! json_decode($value, false, 512, JSON_THROW_ON_ERROR) instanceof \stdClass) {
            throw new DomainException('The candidate ' . $label . ' must be a JSON object.');
        }
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    private function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if ((! is_int($value) && (! is_string($value) || preg_match('/^[1-9]\d*$/D', $value) !== 1))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new DomainException('The candidate contains an invalid ID.');
        }
        return (int) $value;
    }

    /** @param array<string, mixed> $data */
    private function text(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        if (! is_string($value)) {
            throw new DomainException('The candidate ' . $key . ' must be text.');
        }
        return trim($value);
    }

    /** @param array<string, mixed> $data */
    private function boolean(array $data, string $key, bool $default): bool
    {
        $value = $data[$key] ?? $default;
        if (! is_bool($value)) {
            throw new DomainException('The candidate ' . $key . ' must be a boolean.');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function stringList(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (! is_array($value) || ! array_is_list($value)) {
            throw new DomainException('The candidate ' . $key . ' must be a list.');
        }
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new DomainException('The candidate ' . $key . ' must contain text.');
            }
        }
        return $value;
    }
}
