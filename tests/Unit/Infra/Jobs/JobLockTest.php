<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Jobs {
    use ADCT\ParishIntake\Infra\Jobs\JobLock;
    use DateTimeImmutable;
    use FakeWordPressOptionsDatabase;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class JobLockTest extends TestCase
    {
        private const OPTION = 'adct_pi_job_lock_test_job';

        private FakeWordPressOptionsDatabase $database;
        private DateTimeImmutable $now;

        protected function setUp(): void
        {
            $this->database = new_options_database();
            $this->now = new DateTimeImmutable('2026-09-25T01:00:00+02:00');
        }

        public function testAFreeLockIsTakenOnceInANonAutoloadedRowAndReleasedOnlyByItsHolder(): void
        {
            $lock = new JobLock($this->database);
            $token = $lock->acquire('test_job', $this->now, 30);

            self::assertNotNull($token);
            self::assertSame('no', $this->database->autoload[self::OPTION]);
            self::assertTrue($lock->isHeldBy('test_job', $token, $this->now));
            self::assertFalse($lock->isHeldBy('test_job', $token, $this->now->modify('+30 seconds')));
            self::assertNull($lock->acquire('test_job', $this->now, 30));
            self::assertFalse($lock->release('test_job', str_repeat('0', 64)));
            self::assertTrue($lock->release('test_job', $token));
            self::assertArrayNotHasKey(self::OPTION, $this->database->rows);
        }

        public function testAnExpiredLockIsTakenOverAndItsOldHolderCannotReleaseTheNewOne(): void
        {
            $lock = new JobLock($this->database);
            $oldToken = $lock->acquire('test_job', $this->now, 1);
            $later = $this->now->modify('+2 seconds');

            $newToken = $lock->acquire('test_job', $later, 30);

            self::assertNotNull($oldToken);
            self::assertNotNull($newToken);
            self::assertNotSame($oldToken, $newToken);
            self::assertFalse($lock->release('test_job', $oldToken));
            self::assertTrue($lock->isHeldBy('test_job', $newToken, $later));
        }

        public function testAMalformedLockIsReplaced(): void
        {
            $this->database->rows[self::OPTION] = 'not-valid-json';
            $lock = new JobLock($this->database);

            $token = $lock->acquire('test_job', $this->now, 30);

            self::assertNotNull($token);
            self::assertTrue($lock->isHeldBy('test_job', $token, $this->now));
        }

        /** The add_option() lock let a run that checked before a rival's insert overwrite it; INSERT IGNORE cannot. */
        public function testARivalThatInsertsFirstKeepsTheLock(): void
        {
            $rival = new JobLock($this->database);
            $rivalToken = null;
            $this->onFirstQuery('INSERT', function () use ($rival, &$rivalToken): void {
                $rivalToken = $rival->acquire('test_job', $this->now, 30);
            });

            $token = (new JobLock($this->database))->acquire('test_job', $this->now, 30);

            self::assertNull($token);
            self::assertNotNull($rivalToken);
            self::assertTrue($rival->isHeldBy('test_job', $rivalToken, $this->now));
        }

        public function testOnlyOneOfTwoRunsThatBothSawAnExpiredLockTakesItOver(): void
        {
            $this->database->rows[self::OPTION] = json_encode([
                'token' => str_repeat('a', 64),
                'expires_at' => $this->now->getTimestamp() - 1,
            ]);
            $rival = new JobLock($this->database);
            $rivalToken = null;
            $this->onFirstQuery('UPDATE', function () use ($rival, &$rivalToken): void {
                $rivalToken = $rival->acquire('test_job', $this->now, 30);
            });

            $token = (new JobLock($this->database))->acquire('test_job', $this->now, 30);

            self::assertNull($token);
            self::assertNotNull($rivalToken);
            self::assertTrue($rival->isHeldBy('test_job', $rivalToken, $this->now));
        }

        public function testADatabaseErrorIsNotMistakenForAContendedLock(): void
        {
            $this->database->beforeQuery = function (): void {
                $this->database->last_error = 'Lost connection';
            };

            $this->expectException(RuntimeException::class);
            (new JobLock($this->database))->acquire('test_job', $this->now, 30);
        }

        public function testAnInvalidDatabasePrefixIsRefusedBeforeAnyQuery(): void
        {
            $this->database->prefix = 'wp_; DROP TABLE x; --';
            $this->database->beforeQuery = static function (): void {
                self::fail('No query may run with an invalid prefix.');
            };

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The WordPress database prefix is invalid.');
            (new JobLock($this->database))->acquire('test_job', $this->now, 30);
        }

        /** Runs $competitor once, just before the first query starting with $verb, as a rival process would. */
        private function onFirstQuery(string $verb, \Closure $competitor): void
        {
            $fired = false;
            $this->database->beforeQuery = function (string $query) use ($verb, $competitor, &$fired): void {
                if (! $fired && str_starts_with($query, $verb)) {
                    $fired = true;
                    $competitor();
                }
            };
        }
    }
}
