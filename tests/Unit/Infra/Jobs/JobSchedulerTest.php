<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\Infra\Jobs {
    use ADCT\ParishIntake\Tests\Unit\Infra\Jobs\CronFixture;

    function add_action(string $hook, $callback): bool
    {
        CronFixture::$actions[$hook][] = $callback;

        return true;
    }

    function add_filter(string $hook, $callback): bool
    {
        CronFixture::$filters[$hook][] = $callback;

        return true;
    }

    function wp_next_scheduled(string $hook, array $args = [])
    {
        return CronFixture::$scheduledEvents[$hook] ?? false;
    }

    function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = [], bool $wpError = false)
    {
        CronFixture::$scheduleAttempts[] = $hook;

        if (CronFixture::$throwOnSchedule) {
            throw new \RuntimeException('schedule fixture detail');
        }

        CronFixture::$scheduledEvents[$hook] = $timestamp;

        return true;
    }

    function is_wp_error($value): bool
    {
        return false;
    }

    function wp_clear_scheduled_hook(string $hook, array $args = [])
    {
        CronFixture::$clearAttempts[] = $hook;

        if (CronFixture::$throwOnClear) {
            throw new \RuntimeException('clear fixture detail');
        }

        if (! CronFixture::$clearSucceeds) {
            return false;
        }

        unset(CronFixture::$scheduledEvents[$hook]);

        return 1;
    }

    function error_log(string $message): bool
    {
        CronFixture::$logs[] = $message;

        return true;
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Jobs {
    use ADCT\ParishIntake\Core\Support\SystemClock;
    use ADCT\ParishIntake\Infra\Jobs\FrameworkHeartbeatJob;
    use ADCT\ParishIntake\Infra\Jobs\Job;
    use ADCT\ParishIntake\Infra\Jobs\JobLock;
    use ADCT\ParishIntake\Infra\Jobs\JobRunner;
    use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
    use ADCT\ParishIntake\Infra\Jobs\JobState;
    use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
    use ADCT\ParishIntake\Infra\Jobs\JobStepResult;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;

    final class JobSchedulerTest extends TestCase
    {
        protected function setUp(): void
        {
            new_options_database();
            CronFixture::reset();
        }

        public function testStateIsStoredInANonAutoloadedOption(): void
        {
            $store = new JobStateStore();
            $state = new JobState(
                'next-item',
                new DateTimeImmutable('2026-09-25T01:00:00+02:00'),
                new DateTimeImmutable('2026-09-25T01:01:00+02:00'),
                'previous error',
                new DateTimeImmutable('2026-09-25T00:59:00+02:00'),
                3,
                'cron',
                2
            );

            $store->save('test_job', $state);

            self::assertEquals($state, $store->load('test_job'));
            self::assertFalse($GLOBALS['wpdb']->autoload['adct_pi_job_state_test_job']);
        }

        public function testLegacyStateLoadsWithoutTriggerOrFailureCount(): void
        {
            $GLOBALS['wpdb']->rows['adct_pi_job_state_test_job'] = [
                'checkpoint' => null, 'last_run_at' => null, 'last_success_at' => null,
                'last_error_message' => null, 'last_error_at' => null, 'items_processed' => 0,
            ];

            $state = (new JobStateStore())->load('test_job');

            self::assertNull($state->lastTrigger);
            self::assertSame(0, $state->consecutiveFailures);
        }

        public function testCronScheduleFailureIsLoggedAndDoesNotEscapeOrStopOtherJobs(): void
        {
            CronFixture::$throwOnSchedule = true;
            $scheduler = $this->scheduler([new FrameworkHeartbeatJob(), new SecondHeartbeatJob()]);

            $scheduler->scheduleMissingEvents();

            self::assertSame(
                ['adct_pi_job_framework_heartbeat', 'adct_pi_job_second_heartbeat'],
                CronFixture::$scheduleAttempts
            );
            self::assertCount(2, CronFixture::$logs);
            self::assertStringNotContainsString('schedule fixture detail', implode(' ', CronFixture::$logs));
        }

        public function testCronCleanupFailureIsLoggedAndDoesNotEscape(): void
        {
            CronFixture::$throwOnClear = true;
            $scheduler = $this->scheduler();
            $scheduler->clearScheduledEvents();

            CronFixture::$throwOnClear = false;
            CronFixture::$clearSucceeds = false;
            $scheduler->clearScheduledEvents();

            self::assertSame(
                ['adct_pi_job_framework_heartbeat', 'adct_pi_job_framework_heartbeat'],
                CronFixture::$clearAttempts
            );
            self::assertCount(2, CronFixture::$logs);
            self::assertStringNotContainsString('clear fixture detail', implode(' ', CronFixture::$logs));
        }

        public function testUnexpectedCronRunnerFailureIsLoggedAndRecordedWhenPossible(): void
        {
            $database = $GLOBALS['wpdb'];
            $database->beforeQuery = static function (): void {
                throw new \RuntimeException('runner fixture detail');
            };
            $scheduler = $this->scheduler();
            $scheduler->registerHooks();
            $callbacks = CronFixture::$actions[$scheduler->cronHook('framework_heartbeat')];

            self::assertCount(1, $callbacks);
            $callbacks[0]();

            $state = (new JobStateStore())->load('framework_heartbeat');
            self::assertSame('runner fixture detail', $state->lastErrorMessage);
            self::assertNotNull($state->lastErrorAt);
            self::assertCount(1, CronFixture::$logs);
            self::assertStringNotContainsString('runner fixture detail', CronFixture::$logs[0]);
        }

        /** @param Job[] $jobs */
        private function scheduler(?array $jobs = null): JobScheduler
        {
            $clock = new SystemClock();
            $states = new JobStateStore();

            return new JobScheduler(
                $jobs ?? [new FrameworkHeartbeatJob()],
                new JobRunner(new JobLock($GLOBALS['wpdb']), $states, $clock),
                $states,
                $clock
            );
        }
    }

    final class CronFixture
    {
        /** @var array<string, callable[]> */
        public static array $actions = [];

        /** @var array<string, callable[]> */
        public static array $filters = [];

        /** @var array<string, int> */
        public static array $scheduledEvents = [];

        /** @var string[] */
        public static array $scheduleAttempts = [];

        /** @var string[] */
        public static array $clearAttempts = [];

        /** @var string[] */
        public static array $logs = [];

        public static bool $throwOnSchedule = false;
        public static bool $throwOnClear = false;
        public static bool $clearSucceeds = true;

        public static function reset(): void
        {
            self::$actions = self::$filters = self::$scheduledEvents = [];
            self::$scheduleAttempts = self::$clearAttempts = self::$logs = [];
            self::$throwOnSchedule = self::$throwOnClear = false;
            self::$clearSucceeds = true;
        }
    }

    final class SecondHeartbeatJob extends Job
    {
        public function __construct()
        {
            parent::__construct('second_heartbeat', 'Second heartbeat', 600);
        }

        public function processNext(?string $checkpoint): ?JobStepResult
        {
            return null;
        }
    }
}
