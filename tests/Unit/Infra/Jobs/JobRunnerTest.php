<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Jobs {
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Jobs\Job;
    use ADCT\ParishIntake\Infra\Jobs\JobLock;
    use ADCT\ParishIntake\Infra\Jobs\JobRunner;
    use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
    use ADCT\ParishIntake\Infra\Jobs\JobState;
    use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
    use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
    use Closure;
    use DateTimeImmutable;
    use FakeWordPressOptionsDatabase;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class JobRunnerTest extends TestCase
    {
        private const STATE_OPTION = 'adct_pi_job_state_test_job';
        private const LOCK_OPTION = 'adct_pi_job_lock_test_job';

        private FakeWordPressOptionsDatabase $database;
        private FakeJobClock $clock;
        private JobLock $lock;
        private JobStateStore $states;

        protected function setUp(): void
        {
            $this->database = new_options_database();
            $this->clock = new FakeJobClock(new DateTimeImmutable('2026-09-25T00:00:00+02:00'));
            $this->lock = new JobLock($this->database);
            $this->states = new JobStateStore();
        }

        public function testStopsAtTimeBudgetAndResumesFromTheSavedCheckpoint(): void
        {
            $runner = $this->runner(2, 10, 10);
            $job = new TestJob($this->clock, ['first', 'second', 'third'], 1);

            $firstRun = $runner->run($job, true);

            self::assertSame(JobRunStatus::TIME_BUDGET_REACHED, $firstRun->status);
            self::assertSame(2, $firstRun->itemsProcessed);
            self::assertSame('2', $this->states->load($job->id())->checkpoint);
            self::assertSame(['first', 'second'], $job->processedItems);
            self::assertSame([null, '1', '2', '2'], $this->savedCheckpoints());

            $secondRun = $runner->run($job, true);

            self::assertSame(JobRunStatus::COMPLETED, $secondRun->status);
            self::assertSame(1, $secondRun->itemsProcessed);
            self::assertSame('3', $this->states->load($job->id())->checkpoint);
            self::assertSame(['first', 'second', 'third'], $job->processedItems);
        }

        public function testTriggerAndConsecutiveFailuresResetAfterARealSuccess(): void
        {
            $job = new TestJob($this->clock, ['one']);
            $this->states->save($job->id(), new JobState(consecutiveFailures: 2));

            $result = $this->runner()->run($job, true, null, null, 'manual');

            self::assertSame(JobRunStatus::COMPLETED, $result->status);
            self::assertSame('manual', $this->states->load($job->id())->lastTrigger);
            self::assertSame(0, $this->states->load($job->id())->consecutiveFailures);
        }

        public function testStopsAtTheItemBudgetAndSavesEachCheckpoint(): void
        {
            $job = new TestJob($this->clock, ['first', 'second', 'third']);

            $result = $this->runner(60, 2, 180)->run($job, true);

            self::assertSame(JobRunStatus::ITEM_BUDGET_REACHED, $result->status);
            self::assertSame(2, $result->itemsProcessed);
            self::assertSame('2', $this->states->load($job->id())->checkpoint);
            self::assertSame(['first', 'second'], $job->processedItems);
        }

        public function testOverlappingRunIsPrevented(): void
        {
            $job = new TestJob($this->clock, ['one']);
            self::assertNotNull($this->lock->acquire($job->id(), $this->clock->now(), 180));

            $result = $this->runner()->run($job, true);

            self::assertSame(JobRunStatus::LOCKED, $result->status);
            self::assertSame([], $job->processedItems);
            self::assertSame([], $this->database->writes);
        }

        public function testExpiredLockIsRecovered(): void
        {
            $job = new TestJob($this->clock, ['one']);
            $expiredToken = $this->lock->acquire($job->id(), $this->clock->now(), 1);

            $this->clock->advance(2);
            $result = $this->runner()->run($job, true);

            self::assertNotNull($expiredToken);
            self::assertSame(JobRunStatus::COMPLETED, $result->status);
            self::assertSame(['one'], $job->processedItems);
            self::assertFalse($this->lock->isHeldBy($job->id(), $expiredToken, $this->clock->now()));
        }

        public function testARunThatOutlivesItsLockStopsWithoutSavingProgress(): void
        {
            $job = new TestJob($this->clock, ['first', 'second'], 0, null, function (int $position): void {
                $this->clock->advance(200);
            });

            $result = $this->runner(60, 10, 180)->run($job, true);

            self::assertSame(JobRunStatus::LOCK_LOST, $result->status);
            self::assertSame(1, $result->itemsProcessed);
            self::assertNull($this->states->load($job->id())->checkpoint);
        }

        public function testExceptionReleasesTheLockAndRecordsLastError(): void
        {
            $job = new TestJob($this->clock, ['one', 'two'], 0, 0, failureMessage: 'item failed');

            $result = $this->runner()->run($job, true);
            $state = $this->states->load($job->id());

            self::assertSame(JobRunStatus::FAILED, $result->status);
            self::assertSame('item failed', $state->lastErrorMessage);
            self::assertEquals($this->clock->now(), $state->lastErrorAt);
            self::assertNull($state->lastSuccessAt);
            self::assertArrayNotHasKey(self::LOCK_OPTION, $this->database->rows);
        }

        public function testLastSuccessChangesOnlyAfterASuccessfulRun(): void
        {
            $runner = $this->runner();
            self::assertSame(JobRunStatus::COMPLETED, $runner->run(new TestJob($this->clock, ['one']), true)->status);
            $successfulAt = $this->states->load('test_job')->lastSuccessAt;

            $this->clock->advance(1);
            $failing = new TestJob($this->clock, ['placeholder', 'two'], 0, 1, failureMessage: 'next run failed');
            self::assertSame(JobRunStatus::FAILED, $runner->run($failing, true)->status);
            $afterFailure = $this->states->load('test_job');

            self::assertEquals($successfulAt, $afterFailure->lastSuccessAt);
            self::assertSame('next run failed', $afterFailure->lastErrorMessage);

            $this->clock->advance(1);
            $recovered = new TestJob($this->clock, ['placeholder', 'three']);
            self::assertSame(JobRunStatus::COMPLETED, $runner->run($recovered, true)->status);
            $afterRecovery = $this->states->load('test_job');

            self::assertEquals($this->clock->now(), $afterRecovery->lastSuccessAt);
            self::assertSame('next run failed', $afterRecovery->lastErrorMessage);
            self::assertSame(['three'], $recovered->processedItems);
        }

        public function testJobIsSkippedUntilDueUnlessForced(): void
        {
            $runner = $this->runner();
            $job = new TestJob($this->clock, ['one'], 0, null, null, 600);

            self::assertSame(JobRunStatus::COMPLETED, $runner->run($job, true)->status);
            self::assertSame(JobRunStatus::NOT_DUE, $runner->run($job)->status);
            self::assertSame(1, $job->processCalls);

            $this->clock->advance(600);
            self::assertSame(JobRunStatus::COMPLETED, $runner->run($job)->status);
            self::assertSame(2, $job->processCalls);
            self::assertSame(['one'], $job->processedItems);
        }

        public function testAFailingDueCheckIsRecordedAsAFailedRun(): void
        {
            $job = new ThrowingDueCheckJob();

            $result = $this->runner()->run($job, false, null, null, 'cron');
            $state = $this->states->load($job->id());

            self::assertSame(JobRunStatus::FAILED, $result->status);
            self::assertSame('due check failed', $state->lastErrorMessage);
            self::assertEquals($this->clock->now(), $state->lastRunAt);
            self::assertSame('cron', $state->lastTrigger);
            self::assertSame(1, $state->consecutiveFailures);
            self::assertArrayNotHasKey('adct_pi_job_lock_due_check_job', $this->database->rows);
        }

        public function testRunLifecycleBeginsForEachAcquiredJobRun(): void
        {
            $runner = $this->runner();
            $job = new LifecycleAwareTestJob();

            self::assertSame(JobRunStatus::COMPLETED, $runner->run($job, true)->status);
            self::assertSame(JobRunStatus::COMPLETED, $runner->run($job, true)->status);
            self::assertSame(2, $job->beginRunCalls);
        }

        /** #266: only a run a person asked for may skip a wait that cron must keep. */
        public function testOnlyAManualTriggerBeginsAManualRun(): void
        {
            $runner = $this->runner();
            $job = new LifecycleAwareTestJob();

            $runner->run($job, true, null, null, 'cron');
            $runner->run($job, true);
            self::assertSame(0, $job->beginManualRunCalls);

            $runner->run($job, true, null, null, JobRunner::MANUAL);
            self::assertSame(1, $job->beginManualRunCalls);
            self::assertSame(3, $job->beginRunCalls, 'A manual run still resets the per-run state.');
        }

        private function runner(int $timeBudget = 60, int $itemBudget = 10, int $lockTtl = 180): JobRunner
        {
            return new JobRunner($this->lock, $this->states, $this->clock, $timeBudget, $itemBudget, $lockTtl);
        }

        /** @return list<?string> */
        private function savedCheckpoints(): array
        {
            return array_values(array_map(
                static fn (array $write): ?string => $write[1]['checkpoint'],
                array_filter($this->database->writes, static fn (array $write): bool => $write[0] === self::STATE_OPTION)
            ));
        }
    }

    final class FakeJobClock implements ClockInterface
    {
        public function __construct(private DateTimeImmutable $currentTime)
        {
        }

        public function now(): DateTimeImmutable
        {
            return $this->currentTime;
        }

        public function advance(int $seconds): void
        {
            $this->currentTime = $this->currentTime->modify('+' . $seconds . ' seconds');
        }
    }

    final class TestJob extends Job
    {
        private ?Closure $beforeProcess;

        /** @var mixed[] */
        public array $processedItems = [];

        public int $processCalls = 0;

        /** @param mixed[] $items */
        public function __construct(
            private FakeJobClock $clock,
            private array $items,
            private int $secondsPerItem = 0,
            private ?int $failAt = null,
            ?callable $beforeProcess = null,
            int $dueIntervalSeconds = 60,
            private string $failureMessage = 'test failure'
        ) {
            parent::__construct('test_job', 'Test job', $dueIntervalSeconds);
            $this->beforeProcess = $beforeProcess === null ? null : Closure::fromCallable($beforeProcess);
        }

        public function processNext(?string $checkpoint): ?JobStepResult
        {
            ++$this->processCalls;
            $position = $checkpoint === null ? 0 : (int) $checkpoint;

            if ($this->beforeProcess !== null) {
                ($this->beforeProcess)($position, $this);
            }

            if ($this->failAt === $position) {
                throw new RuntimeException($this->failureMessage);
            }

            if (! array_key_exists($position, $this->items)) {
                return null;
            }

            $this->processedItems[] = $this->items[$position];
            $this->clock->advance($this->secondsPerItem);
            $nextPosition = (string) ($position + 1);

            return $position + 1 >= count($this->items)
                ? JobStepResult::completeAt($nextPosition)
                : JobStepResult::continueAt($nextPosition);
        }
    }

    final class LifecycleAwareTestJob extends Job
    {
        public int $beginRunCalls = 0;
        public int $beginManualRunCalls = 0;

        public function __construct()
        {
            parent::__construct('lifecycle_job', 'Lifecycle job', 60);
        }

        public function beginRun(): void
        {
            ++$this->beginRunCalls;
        }

        public function beginManualRun(): void
        {
            ++$this->beginManualRunCalls;
            parent::beginManualRun();
        }

        public function processNext(?string $checkpoint): ?JobStepResult
        {
            return JobStepResult::completeAt((string) $this->beginRunCalls);
        }
    }

    final class ThrowingDueCheckJob extends Job
    {
        public function __construct()
        {
            parent::__construct('due_check_job', 'Due check job', 60);
        }

        public function isDue(DateTimeImmutable $now, JobState $state): bool
        {
            throw new RuntimeException('due check failed');
        }

        public function processNext(?string $checkpoint): ?JobStepResult
        {
            return null;
        }
    }
}
