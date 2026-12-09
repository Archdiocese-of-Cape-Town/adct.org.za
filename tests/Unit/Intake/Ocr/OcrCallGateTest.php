<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressOptionsStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Intake\Ocr {
    use ADCT\ParishIntake\Core\Ports\ClockInterface;
    use ADCT\ParishIntake\Infra\Tokens\ActionTokenRateLimitStoreInterface;
    use ADCT\ParishIntake\Intake\Ocr\OcrCallGate;
    use DateTimeImmutable;
    use DateTimeZone;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class OcrCallGateTest extends TestCase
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

            self::assertTrue((new OcrCallGate($limits, new FixedClock()))->reserve());
            self::assertSame([hash('sha256', 'adct_pi_ocr_daily_calls')], $limits->scopeHashes);
            self::assertNotSame(hash('sha256', 'adct_pi_ai_daily_calls'), $limits->scopeHashes[0]);
            self::assertSame(['2026-10-03 00:00:00'], $limits->windowStarts);
            self::assertSame([25], $limits->limits, 'the default cap sits inside the free tier');
        }

        public function testAGivenCapIsPassedToTheStore(): void
        {
            $limits = new RecordingRateLimitStore();
            (new OcrCallGate($limits, new FixedClock(), 7))->reserve();

            self::assertSame([7], $limits->limits);
        }

        public function testASpentCapStopsTheCall(): void
        {
            $limits = new RecordingRateLimitStore();
            $limits->allowed = false;

            self::assertFalse((new OcrCallGate($limits, new FixedClock()))->reserve());
        }

        public function testARateLimitHoldsEveryPosterBackAndNeverShortensAnExistingCooldown(): void
        {
            $limits = new RecordingRateLimitStore();
            $gate = new OcrCallGate($limits, new FixedClock());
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

            self::assertTrue((new OcrCallGate(new RecordingRateLimitStore(), new FixedClock()))->reserve());
        }

        #[DataProvider('unusableCaps')]
        public function testAnUnusableCapIsRejectedAtConstruction(int $cap): void
        {
            $this->expectException(\InvalidArgumentException::class);

            new OcrCallGate(new RecordingRateLimitStore(), new FixedClock(), $cap);
        }

        public static function unusableCaps(): iterable
        {
            yield 'zero' => [0];
            yield 'negative' => [-1];
            yield 'above the ceiling' => [1001];
        }

        private static function now(): DateTimeImmutable
        {
            return (new FixedClock())->now();
        }
    }

    final class FixedClock implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-10-03T22:05:00', new DateTimeZone('Africa/Johannesburg'));
        }
    }

    final class RecordingRateLimitStore implements ActionTokenRateLimitStoreInterface
    {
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
