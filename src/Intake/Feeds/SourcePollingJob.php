<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Feeds;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
use ADCT\ParishIntake\Intake\SourceHealthRecorder;
use ADCT\ParishIntake\Intake\SourceRepository;
use RuntimeException;
use Throwable;

/**
 * Job `poll_sources` (ADR 0031, 0033): one due calendar, PDF or web feed source per step, oldest ID first. A run stops
 * taking new sources after 30 seconds, so with one fetch (at most 15 s) and parse it stays well under 90 s.
 * A failing source is recorded on the source (and so on Health) and never stops the others.
 */
final class SourcePollingJob extends Job
{
    public const ID = 'poll_sources';
    private const RUN_SECONDS = 30.0;

    private float $startedAt = 0.0;

    public function __construct(
        private readonly SourceRepository $sources,
        private readonly FeedPoller $poller,
        private readonly SourceHealthRecorder $health,
        private readonly ClockInterface $clock
    ) {
        parent::__construct(self::ID, 'Poll calendar, PDF and web feed sources', 600);
    }

    public function beginRun(): void
    {
        $this->startedAt = microtime(true);
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        if ($this->startedAt > 0.0 && microtime(true) - $this->startedAt > self::RUN_SECONDS) {
            return null; // the next run carries on from the checkpoint
        }
        $after = ctype_digit($checkpoint ?? '') ? (int) $checkpoint : 0;
        $source = $this->sources->findDueFeeds($after, 1)[0] ?? null;
        if ($source === null) {
            return $after === 0 ? null : JobStepResult::completeAt(null);
        }
        try {
            $changes = $this->poller->poll($source);
            $this->health->recordSuccess($source->id, $changes > 0 ? $this->clock->now() : null);
        } catch (Throwable $failure) {
            $this->health->recordFailure($source->id, $failure instanceof RuntimeException
                ? $failure->getMessage()
                : 'Unexpected ' . get_class($failure) . ' while reading the source.');
        }

        return JobStepResult::continueAt((string) $source->id);
    }
}
