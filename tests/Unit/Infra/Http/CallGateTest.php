<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Http {
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStore;
    use ADCT\ParishIntake\Infra\Http\CallGate;
    use ADCT\ParishIntake\Infra\Http\ProviderUsage;
    use DateTimeImmutable;
    use DateTimeZone;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class CallGateTest extends TestCase
    {
        private const COOLDOWN = 'adct_parish_intake_ocr_backoff_until';

        private \FakeWordPressOptionsDatabase $options;

        protected function setUp(): void
        {
            $this->options = new_options_database();
        }

        public function testTheCapIsCountedInItsOwnUtcDayBucketSoItCannotDrainTheAiBudget(): void
        {
            $limits = new RecordingRateLimitStore();

            self::assertTrue(self::gate($limits)->reserve());
            self::assertTrue(self::gate($limits, CallGate::AI, 50)->reserve());
            self::assertSame([hash('sha256', 'adct_pi_ocr_daily_calls'), hash('sha256', 'adct_pi_ai_daily_calls')], $limits->scopeHashes);
            self::assertSame(['2026-10-03 00:00:00', '2026-10-03 00:00:00'], $limits->windowStarts);
            self::assertSame([25, 50], $limits->limits);
        }

        public function testAGivenCapIsPassedToTheStore(): void
        {
            $limits = new RecordingRateLimitStore();
            self::gate($limits, CallGate::OCR, 7)->reserve();

            self::assertSame([7], $limits->limits);
        }

        public function testASpentCapStopsTheCall(): void
        {
            $limits = new RecordingRateLimitStore();
            $limits->allowed = false;

            self::assertFalse(self::gate($limits)->reserve());
        }

        public function testARateLimitHoldsEveryPosterBackAndNeverShortensAnExistingCooldown(): void
        {
            $limits = new RecordingRateLimitStore();
            $gate = self::gate($limits);
            $gate->backOff(600);
            $gate->backOff(60);

            self::assertFalse($gate->reserve(), 'the next run must not walk into the same rate limit');
            self::assertSame([], $limits->scopeHashes, 'a cooling-down gate spends no unit');
            self::assertSame(self::now()->getTimestamp() + 600, (int) $this->options->rows[self::COOLDOWN]);
            self::assertFalse($this->options->autoload[self::COOLDOWN]);
        }

        public function testTheCooldownExpiresOnItsOwn(): void
        {
            $this->options->rows[self::COOLDOWN] = self::now()->getTimestamp() - 1;

            self::assertTrue(self::gate(new RecordingRateLimitStore())->reserve());
        }

        #[DataProvider('unusableCaps')]
        public function testAnUnusableCapIsRejectedAtConstruction(int $cap): void
        {
            $this->expectException(\InvalidArgumentException::class);

            self::gate(new RecordingRateLimitStore(), CallGate::AI, $cap);
        }

        public static function unusableCaps(): iterable
        {
            yield 'zero' => [0];
            yield 'negative' => [-1];
            yield 'above the ceiling' => [1001];
        }

        public function testEachProviderCoolsDownOnItsOwnOption(): void
        {
            self::gate(new RecordingRateLimitStore(), CallGate::AI, 50)->backOff(300);

            self::assertArrayHasKey('adct_parish_intake_ai_backoff_until', $this->options->rows);
            self::assertTrue(self::gate(new RecordingRateLimitStore())->reserve(), 'an AI cooldown does not hold OCR back');
        }

        /** ADR 0032: every reservation is counted as a request, a cap hit or a cooldown skip, under its labels. */
        public function testEachDecisionAndOutcomeIsCountedForTheUsageReport(): void
        {
            $limits = new RecordingRateLimitStore();
            $usage = new RecordingUsage();
            $gate = new CallGate($limits, new FixedClock(), CallGate::AI, 50, $usage);

            $gate->reserve('groq', 'model-a');
            $limits->allowed = false;
            $gate->reserve('groq', 'model-a');
            $gate->record(ProviderUsage::TIMEOUTS, 'groq', 'model-a');
            $gate->backOff(300);
            $gate->reserve('groq', 'model-a');

            self::assertSame([
                ['ai', 'groq', 'model-a', ProviderUsage::CALLS],
                ['ai', 'groq', 'model-a', ProviderUsage::CAP_HITS],
                ['ai', 'groq', 'model-a', ProviderUsage::TIMEOUTS],
                ['ai', 'groq', 'model-a', ProviderUsage::COOLDOWN_SKIPS],
            ], $usage->records);
        }

        public function testAGateWithoutAUsageStoreStillWorks(): void
        {
            $gate = self::gate(new RecordingRateLimitStore());

            self::assertTrue($gate->reserve('OCR.space'));
            $gate->record(ProviderUsage::FAILURES, 'OCR.space');
        }

        private static function gate(RecordingRateLimitStore $limits, string $provider = CallGate::OCR, int $cap = 25): CallGate
        {
            return new CallGate($limits, new FixedClock(), $provider, $cap);
        }

        private static function now(): DateTimeImmutable
        {
            return (new FixedClock())->now();
        }
    }

    final class RecordingUsage extends ProviderUsage
    {
        /** @var list<array{string, string, string, string}> */
        public array $records = [];

        public function __construct()
        {
        }

        public function record(string $service, string $provider, string $model, string $counter): void
        {
            $this->records[] = [$service, $provider, $model, $counter];
        }
    }

    final class FixedClock implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-10-03T22:05:00', new DateTimeZone('Africa/Johannesburg'));
        }
    }

    final class RecordingRateLimitStore extends ActionTokenRateLimitStore
    {
        public function __construct()
        {
        }

        public bool $allowed = true;
        /** @var list<string> */
        public array $scopeHashes = [];
        /** @var list<int> */
        public array $limits = [];
        /** @var list<string> */
        public array $windowStarts = [];

        public function consume(string $scopeHash, DateTimeImmutable $windowStart, int $limit): bool
        {
            $this->scopeHashes[] = $scopeHash;
            $this->limits[] = $limit;
            $this->windowStarts[] = $windowStart->format('Y-m-d H:i:s');

            return $this->allowed;
        }
    }
}
