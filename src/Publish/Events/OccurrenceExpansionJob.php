<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish\Events;

use ADCT\ParishIntake\Core\Events\OccurrenceWindow;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobState;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Daily: rebuild every published event's occurrences, one per step, in a window fixed when the pass starts. */
final class OccurrenceExpansionJob extends Job
{
    public function __construct(
        private Occurrences $occurrences,
        private ClockInterface $clock,
        private DateTimeZone $timezone
    ) {
        parent::__construct('expand_occurrences', 'Expand event occurrences', 86400);
    }

    public function isDue(DateTimeImmutable $now, JobState $state): bool
    {
        return $state->checkpoint !== null || parent::isDue($now, $state);
    }

    /** The checkpoint is "<last event id>|<window start>|<window end>". */
    public function processNext(?string $checkpoint): ?JobStepResult
    {
        if ($checkpoint === null) {
            $eventId = 0;
            $window = OccurrenceWindow::rollingTwelveMonths($this->clock->now(), $this->timezone);
        } else {
            $parts = explode('|', $checkpoint);
            if (count($parts) !== 3 || preg_match('/^[1-9]\d*$/', $parts[0]) !== 1
                || ! is_int($eventId = filter_var($parts[0], FILTER_VALIDATE_INT))) {
                throw new InvalidArgumentException('The occurrence expansion checkpoint is invalid.');
            }
            $window = OccurrenceWindow::fromLocalDates($parts[1], $parts[2], $this->timezone);
        }

        $next = $this->occurrences->nextEventIdAfter($eventId);
        if ($next === null) {
            return $checkpoint === null ? null : JobStepResult::completeAt(null);
        }
        if ($next <= $eventId) {
            throw new RuntimeException('Occurrence maintenance returned an invalid event cursor.');
        }
        $this->occurrences->rebuildEvent($next, $window);
        $following = $this->occurrences->nextEventIdAfter($next);
        if ($following === null) {
            return JobStepResult::completeAt(null);
        }
        if ($following <= $next) {
            throw new RuntimeException('Occurrence maintenance returned an invalid next-event cursor.');
        }
        return JobStepResult::continueAt(
            $next . '|' . $window->startLocal->format('Y-m-d') . '|' . $window->endLocal->format('Y-m-d')
        );
    }
}
