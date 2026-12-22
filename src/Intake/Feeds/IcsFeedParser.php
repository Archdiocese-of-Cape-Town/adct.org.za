<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Events\RRuleValidator;
use ADCT\ParishIntake\Core\Sources\FeedEvent;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Reads an iCalendar feed with sabre/vobject (ADR 0031) into FeedEvents in the site timezone. A rule our
 * recurrence model accepts is kept as RRULE; any other rule is expanded into dates for 120 days from the 1st of this month.
 * Library classes are resolved by name, plain then prefixed (ADR 0024).
 */
final class IcsFeedParser
{
    public const MAX_COMPONENTS = 5000;
    public const MAX_EVENTS = 500;
    public const HORIZON_DAYS = 365;
    public const EXPANSION_DAYS = 120;
    private const MAX_EXPANDED = 60;
    /** Instances walked to find where a COUNT or UNTIL series ends; a longer one counts as still running. */
    private const MAX_WALK = 500;
    /** A feed that takes longer than this to read fails the poll instead of running the job out of time. */
    public const MAX_SECONDS = 20.0;
    /**
     * The rule parts sabre's iterator is trusted with. Some others loop for ever on rules no calendar needs
     * (BYHOUR=25, or a yearly BYYEARDAY with BYDAY), so a rule with them is skipped unread.
     */
    private const WALKABLE_PARTS = ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'BYSETPOS', 'WKST'];

    private const READER = ['Sabre\\VObject\\Reader', 'ADCT\\ParishIntake\\Dependencies\\Sabre\\VObject\\Reader'];
    private const ITERATOR = ['Sabre\\VObject\\Recur\\EventIterator', 'ADCT\\ParishIntake\\Dependencies\\Sabre\\VObject\\Recur\\EventIterator'];

    public function __construct(
        private readonly DateTimeZone $zone,
        private readonly RRuleValidator $rules = new RRuleValidator(),
        private readonly float $maxSeconds = self::MAX_SECONDS
    ) {
    }

    /**
     * @return array{events: list<FeedEvent>, keys: list<string>, skipped: int} keys holds every item in the feed,
     *     inside the window or not, so an item outside it is never taken for one that vanished
     */
    public function parse(string $ics, DateTimeImmutable $now, ?int $parishId): array
    {
        $reader = self::resolve(self::READER);
        try {
            $calendar = $reader::read($ics, $reader::OPTION_FORGIVING);
        } catch (Throwable) {
            throw new RuntimeException('The calendar file could not be read.');
        }
        if ($calendar === null || strtoupper((string) $calendar->name) !== 'VCALENDAR') {
            throw new RuntimeException('The file is not an iCalendar calendar.');
        }
        $components = $calendar->select('VEVENT');
        if (count($components) > self::MAX_COMPONENTS) {
            throw new RuntimeException('The calendar has more than ' . self::MAX_COMPONENTS . ' events.');
        }
        $started = microtime(true);
        $from = $now->modify('-1 day');
        $until = $now->add(new DateInterval('P' . self::HORIZON_DAYS . 'D'));
        // A moved or cancelled instance is left out of its series, and a moved one becomes its own item.
        $moved = [];
        foreach ($components as $component) {
            if (! isset($component->{'RECURRENCE-ID'})) {
                continue;
            }
            try {
                $moved[(string) $component->UID][] = $this->local($component->{'RECURRENCE-ID'}, ! $component->{'RECURRENCE-ID'}->hasTime());
            } catch (Throwable) {
                // Unreadable: the component is skipped (and counted) in the loop below; its series is left whole.
            }
        }
        $events = [];
        $keys = [];
        $skipped = 0;
        foreach ($components as $component) {
            $uid = trim((string) $component->UID);
            if ($uid === '' || ! isset($component->DTSTART)) {
                ++$skipped;
                continue;
            }
            $recurrenceId = '';
            if (isset($component->{'RECURRENCE-ID'})) {
                try {
                    $recurrenceId = $component->{'RECURRENCE-ID'}->getDateTime($this->zone)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
                } catch (Throwable) {
                    // One unreadable override must not fail the whole calendar: skip it, but keep a key (from its raw
                    // value) so the item is not taken for one that vanished.
                    $keys[] = FeedEvent::keyOf($uid, 'unreadable|' . mb_substr(trim((string) $component->{'RECURRENCE-ID'}), 0, 100));
                    ++$skipped;
                    continue;
                }
            }
            $key = FeedEvent::keyOf($uid, $recurrenceId);
            $keys[] = $key;
            if (count($events) >= self::MAX_EVENTS) {
                continue;
            }
            if (microtime(true) - $started > $this->maxSeconds) {
                throw new RuntimeException('The calendar took too long to read, so nothing was changed.');
            }
            try {
                $event = $this->event($component, $key, $uid, $recurrenceId === '' ? ($moved[$uid] ?? []) : [], $from, $until, $parishId);
            } catch (Throwable) {
                $event = null;
            }
            if ($event === false) {
                continue; // outside the window
            }
            if ($event === null) {
                ++$skipped;
                continue;
            }
            $events[] = $event;
        }

        return ['events' => $events, 'keys' => $keys, 'skipped' => $skipped];
    }

    /**
     * @param list<string> $movedInstances local starts of this series' overridden instances
     * @return FeedEvent|false|null false outside the window, null when unreadable
     */
    private function event(object $component, string $key, string $uid, array $movedInstances, DateTimeImmutable $from, DateTimeImmutable $until, ?int $parishId): FeedEvent|false|null
    {
        $allDay = ! $component->DTSTART->hasTime();
        $start = $component->DTSTART->getDateTime($this->zone)->setTimezone($this->zone);
        $end = null;
        if (isset($component->DTEND)) {
            $end = $component->DTEND->getDateTime($this->zone)->setTimezone($this->zone);
        } elseif (isset($component->DURATION)) {
            $end = $start->add($component->DURATION->getDateInterval());
        }
        if ($allDay && $end !== null) {
            $end = $end->modify('-1 day'); // DTEND of an all-day event is exclusive; ours is inclusive.
        }
        if ($end !== null && $end <= $start && ! ($allDay && $end->format('Y-m-d') > $start->format('Y-m-d'))) {
            $end = null;
        }
        $length = $end === null ? null : $start->diff($end);
        $notes = [];
        $recurrence = [];
        $rdates = [];
        $exdates = $movedInstances;
        foreach ($component->select('EXDATE') as $property) {
            foreach ($property->getDateTimes($this->zone) as $date) {
                $exdates[] = $this->format($date, $allDay);
            }
        }
        foreach ($component->select('RDATE') as $property) {
            if (strtoupper((string) ($property['VALUE'] ?? '')) !== 'PERIOD') {
                foreach ($property->getDateTimes($this->zone) as $date) {
                    $rdates[] = $this->format($date, $allDay);
                }
            }
        }
        $next = $start;
        $last = max([$start, ...array_map(fn (string $date): DateTimeImmutable => new DateTimeImmutable($date, $this->zone), $rdates)]);
        if (isset($component->RRULE)) {
            $rule = self::withoutHarmlessWeekStart((string) $component->RRULE->getValue());
            if (! self::walkable($rule)) {
                return null;
            }
            $valid = $this->rules->validate($rule, $allDay);
            $iterator = self::resolve(self::ITERATOR);
            try {
                $instances = new $iterator($component, null, $this->zone);
                $instances->fastForward($from);
                if (! $instances->valid()) {
                    return false; // the series has ended
                }
                $next = $instances->getDtStart()->setTimezone($this->zone);
            } catch (Throwable) {
                $instances = null; // too many instances to walk: keep the rule and let review decide
            }
            $last = $instances === null ? null : self::lastStart($instances, $rule);
            if ($valid->isValid()) {
                $recurrence = ['rrule' => (string) $valid->normalizedRule];
            } elseif ($instances === null) {
                return null;
            } else {
                // Our recurrence model cannot hold this rule, so 120 days of it become single dates. The window
                // starts on the 1st of this month, so the dates (and the content hash) move monthly, not daily.
                $anchor = $from->setTimezone($this->zone)->modify('first day of this month midnight');
                $instances = new $iterator($component, null, $this->zone);
                $instances->fastForward($anchor);
                $limit = $anchor->add(new DateInterval('P' . self::EXPANSION_DAYS . 'D'));
                $dates = [];
                while ($instances->valid() && $instances->getDtStart() < $limit && count($dates) < self::MAX_EXPANDED) {
                    $dates[] = $instances->getDtStart()->setTimezone($this->zone);
                    $instances->next();
                }
                if ($dates === []) {
                    return false;
                }
                $start = array_shift($dates);
                $end = $length === null ? null : $start->add($length);
                $rdates = array_map(fn (DateTimeImmutable $date): string => $this->format($date, $allDay), $dates);
                $exdates = [];
                $notes[] = 'The calendar repeats this event in a way the events page cannot store, so its dates for '
                    . self::EXPANSION_DAYS . ' days from the 1st of this month are listed instead. Check them before approving.';
            }
        } elseif (($end ?? $start) < $from) {
            return false;
        }
        if ($next > $until) {
            return false;
        }
        $title = FeedEvent::plainText((string) $component->SUMMARY, 191);
        $location = FeedEvent::plainText((string) $component->LOCATION, 191);
        $fields = [
            'title' => $title === '' ? 'Untitled calendar event' : $title,
            'description' => FeedEvent::plainText((string) $component->DESCRIPTION, 5000, true),
            'event_date' => $start->format('Y-m-d'),
            'all_day' => $allDay,
        ];
        if (! $allDay) {
            $fields['event_time'] = $start->format('H:i');
        }
        if ($end !== null) {
            $fields['event_end_date'] = $end->format('Y-m-d');
            if (! $allDay) {
                $fields['event_end_time'] = $end->format('H:i');
            }
        }
        if ($location !== '') {
            $fields['venue_text'] = $location;
        }
        if ($parishId !== null) {
            $fields['parish_id'] = $parishId;
        }
        $fields += [
            'exdates' => array_values(array_unique($exdates)),
            'rdates' => array_values(array_unique(array_diff($rdates, $exdates))),
            'status_flag' => 'scheduled',
            'source_snippet' => trim($fields['title'] . ' · ' . $start->format($allDay ? 'j M Y' : 'j M Y H:i') . ($location === '' ? '' : ' · ' . $location)),
        ];
        $cancelled = strtoupper(trim((string) $component->STATUS)) === 'CANCELLED';

        return new FeedEvent(
            $key,
            mb_substr($uid, 0, 191),
            max(0, (int) (string) $component->SEQUENCE),
            $cancelled,
            $fields,
            $recurrence,
            $last === null ? null : $this->endOfOccurrence($last, $length, $allDay)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $notes
        );
    }

    /**
     * When the occurrence starting at $start is over: its start plus the event's length. An all-day occurrence lasts
     * until the end of its last day in the site's time zone (so on its own day it is still ahead); an event with no
     * end ends when it starts.
     */
    private function endOfOccurrence(DateTimeImmutable $start, ?DateInterval $length, bool $allDay): DateTimeImmutable
    {
        $start = $start->setTimezone($this->zone);
        if ($allDay) {
            // $length is from the first day to the inclusive last day, so the day after that is midnight local.
            return $start->setTime(0, 0)->modify('+' . (($length?->days ?: 0) + 1) . ' days');
        }

        return $length === null ? $start : $start->add($length);
    }

    /** Whether sabre may walk the rule: only the parts and frequencies a parish calendar uses. */
    private static function walkable(string $rule): bool
    {
        foreach (explode(';', $rule) as $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (! in_array($name, self::WALKABLE_PARTS, true)
                || ($name === 'FREQ' && ! in_array($value, ['HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where the series ends, walking on from its next instance: its last instance when COUNT or UNTIL ends it within MAX_WALK instances,
     * otherwise null (still running), so a vanished series asks for a cancellation until it has ended.
     */
    private static function lastStart(object $instances, string $rule): ?DateTimeImmutable
    {
        if (preg_match('/(?:^|;)(?:COUNT|UNTIL)=/', $rule) !== 1) {
            return null;
        }
        $last = null;
        try {
            for ($walked = 0; $instances->valid() && $walked < self::MAX_WALK; ++$walked) {
                $last = $instances->getDtStart();
                $instances->next();
            }

            return $instances->valid() ? null : $last;
        } catch (Throwable) {
            return null;
        }
    }

    /** WKST only changes a WEEKLY rule with an INTERVAL above 1 and BYDAY; elsewhere it is dropped. */
    private static function withoutHarmlessWeekStart(string $rule): string
    {
        $parts = [];
        foreach (explode(';', strtoupper(trim($rule))) as $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$name] = $value;
        }
        if (isset($parts['WKST']) && ! (($parts['FREQ'] ?? '') === 'WEEKLY' && (int) ($parts['INTERVAL'] ?? 1) > 1 && isset($parts['BYDAY']))) {
            unset($parts['WKST']);
        }

        return implode(';', array_map(static fn (string $name, string $value): string => $name . '=' . $value, array_keys($parts), $parts));
    }

    private function local(object $property, bool $allDay): string
    {
        return $this->format($property->getDateTime($this->zone), $allDay);
    }

    private function format(DateTimeImmutable $date, bool $allDay): string
    {
        $date = $date->setTimezone($this->zone);

        return $allDay ? $date->format('Y-m-d') . 'T00:00' : $date->format('Y-m-d\TH:i');
    }

    /** @param list<string> $names */
    private static function resolve(array $names): string
    {
        foreach ($names as $name) {
            if (class_exists($name)) {
                return $name;
            }
        }

        throw new RuntimeException('The calendar reader is not available in this installation.');
    }
}
