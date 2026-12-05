<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\WordPress\Jobs {
    // Option functions come from tests/Support/WordPressOptionsStubs.php.

    function is_email(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    function admin_url(string $path = ''): string
    {
        return 'https://example.test/wp-admin/' . $path;
    }

    function error_log(string $message): bool
    {
        \ADCT\ParishIntake\Tests\Unit\WordPress\Jobs\HealthAlertsTest::$logs[] = $message;

        return true;
    }
}

namespace ADCT\ParishIntake\Tests\Unit\WordPress\Jobs {

    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Jobs\FrameworkHeartbeatJob;
    use ADCT\ParishIntake\Infra\Jobs\JobLock;
    use ADCT\ParishIntake\Infra\Jobs\JobRunner;
    use ADCT\ParishIntake\Infra\Jobs\JobScheduler;
    use ADCT\ParishIntake\Infra\Jobs\JobState;
    use ADCT\ParishIntake\Infra\Jobs\JobStateStore;
    use ADCT\ParishIntake\Infra\Mail\MailerInterface;
    use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
    use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
    use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
    use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
    use ADCT\ParishIntake\WordPress\Database\Repository\SourceRepository;
    use ADCT\ParishIntake\WordPress\Jobs\HealthAlerts;
    use ADCT\ParishIntake\WordPress\Jobs\WordPressInboundMessageProcessingFailureLogger;
    use DateTimeImmutable;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class HealthAlertsTest extends TestCase
    {
        /** @var string[] */
        public static array $logs = [];

        protected function setUp(): void
        {
            new_options_database();
            self::$logs = [];
        }

        public function testFailureAlertsAreDeduplicatedUntilRecoveryAndRateLimited(): void
        {
            $clock = new class implements ClockInterface {
                public DateTimeImmutable $date;
                public function __construct()
                {
                    $this->date = new DateTimeImmutable('2026-09-25T12:00:00+02:00');
                }
                public function now(): DateTimeImmutable
                {
                    return $this->date;
                }
            };
            $store = new JobStateStore();
            $store->save('framework_heartbeat', new JobState(
                lastRunAt: $clock->now(),
                consecutiveFailures: 3
            ));
            $mailer = new class implements MailerInterface {
                /** @var list<OutboundEmail> */
                public array $sent = [];
                public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
                {
                    $this->sent[] = $email;
                    return new MailQueueEnqueueResult(count($this->sent), MailQueueStatus::QUEUED, false);
                }
            };
            $database = $this->createMock(DatabaseConnectionInterface::class);
            $sources = new SourceRepository($database);
            $database->method('prefix')->willReturn('wp_');
            $database->method('getResults')->willReturn([]);
            $database->method('lastError')->willReturn('');
            $scheduler = new JobScheduler(
                [new FrameworkHeartbeatJob()],
                new JobRunner(new JobLock($GLOBALS['wpdb']), $store, $clock),
                $store, $clock
            );
            $GLOBALS['wpdb']->rows['admin_email'] = 'admin@example.test';
            $alerts = new HealthAlerts($scheduler, $store, $sources, $mailer, $clock);

            $alerts->check();
            $alerts->check();
            self::assertCount(1, $mailer->sent);
            self::assertSame('health:job_framework_heartbeat:' . $clock->now()->getTimestamp(),
                $mailer->sent[0]->groupKey);

            $store->save('framework_heartbeat', new JobState(lastRunAt: $clock->now()));
            $alerts->check();
            $store->save('framework_heartbeat', new JobState(
                lastRunAt: $clock->now(), consecutiveFailures: 3
            ));
            $alerts->check();
            self::assertCount(1, $mailer->sent);

            $clock->date = $clock->date->modify('+25 hours');
            $store->save('framework_heartbeat', new JobState(lastRunAt: $clock->now()));
            $alerts->check();
            $store->save('framework_heartbeat', new JobState(
                lastRunAt: $clock->now(), consecutiveFailures: 3
            ));
            $alerts->check();
            self::assertCount(2, $mailer->sent);
        }

        public function testStalledHeartbeatAlertsOnlyOnce(): void
        {
            $clock = new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-09-25T12:00:00+02:00');
                }
            };
            $mailer = new class implements MailerInterface {
                public int $count = 0;
                public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
                {
                    return new MailQueueEnqueueResult(++$this->count, MailQueueStatus::QUEUED, false);
                }
            };
            $database = $this->createMock(DatabaseConnectionInterface::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('getResults')->willReturn([]);
            $database->method('lastError')->willReturn('');
            $states = new JobStateStore();
            $scheduler = new JobScheduler([new FrameworkHeartbeatJob()],
                new JobRunner(new JobLock($GLOBALS['wpdb']), $states, $clock), $states, $clock);
            $GLOBALS['wpdb']->rows['admin_email'] = 'admin@example.test';
            $GLOBALS['wpdb']->rows['adct_pi_health_started_at'] = $clock->now()->getTimestamp() - 8100;
            $alerts = new HealthAlerts($scheduler, $states, new SourceRepository($database), $mailer, $clock);

            self::assertFalse($alerts->isStalled());
            $alerts->check();
            self::assertSame(0, $mailer->count);
            $GLOBALS['wpdb']->rows['adct_pi_health_started_at']--;
            self::assertTrue($alerts->isStalled());
            $alerts->check();
            $alerts->check();
            self::assertSame(1, $mailer->count);
            $states->save('framework_heartbeat', new JobState(lastRunAt: $clock->now()));
            self::assertFalse($alerts->isStalled());
        }

        public function testSourceAlertRequiresThreeFailuresAndResetsAfterRecovery(): void
        {
            $clock = new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-09-25T12:00:00+02:00');
                }
            };
            $mailer = new class implements MailerInterface {
                public int $count = 0;
                public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
                {
                    return new MailQueueEnqueueResult(++$this->count, MailQueueStatus::QUEUED, false);
                }
            };
            $failures = 2;
            $database = $this->createMock(DatabaseConnectionInterface::class);
            $database->method('prefix')->willReturn('wp_');
            $database->method('lastError')->willReturn('');
            $database->method('getResults')->willReturnCallback(
                static function () use (&$failures): array {
                    return [['id' => '19', 'consecutive_failures' => (string) $failures]];
                }
            );
            $states = new JobStateStore();
            $states->save('framework_heartbeat', new JobState(lastRunAt: $clock->now()));
            $scheduler = new JobScheduler([new FrameworkHeartbeatJob()],
                new JobRunner(new JobLock($GLOBALS['wpdb']), $states, $clock), $states, $clock);
            $GLOBALS['wpdb']->rows['admin_email'] = 'admin@example.test';
            $alerts = new HealthAlerts($scheduler, $states, new SourceRepository($database), $mailer, $clock);

            $alerts->check();
            self::assertSame(0, $mailer->count);
            $failures = 3;
            $alerts->check();
            $alerts->check();
            self::assertSame(1, $mailer->count);
            $failures = 0;
            $alerts->check();
            self::assertArrayNotHasKey('adct_pi_health_incident_source_19', $GLOBALS['wpdb']->rows);
        }

        public function testInboundProcessingFailureLogContainsOnlyDiagnosticMetadata(): void
        {
            $logger = new WordPressInboundMessageProcessingFailureLogger();
            $logger->logFailure(41, 'pipeline_parse', RuntimeException::class);

            self::assertSame([
                '[ADCT Parish Intake] Inbound message processing failed (message_id=41 context=pipeline_parse exception=RuntimeException).',
            ], self::$logs);
        }
    }
}
