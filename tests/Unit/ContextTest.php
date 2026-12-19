<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit;

use ADCT\ParishIntake\Confirm\ConfirmationResendService;
use ADCT\ParishIntake\Review\ReviewQueuePage;
use ADCT\ParishIntake\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The composition root itself. Each test runs in its own process because it
 * sets a global `$wpdb` and loads the global WordPress stubs.
 */
final class ContextTest extends TestCase
{
    /**
     * Regression: the old Plugin built the review screen before the mail queue
     * and token service, so its resend service was always null and the
     * "Resend confirmation" panel never rendered on a real site.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheReviewScreenGetsAWorkingResendService(): void
    {
        $context = self::context();

        $page = $context->reviewQueuePage();
        $service = (new ReflectionMethod(ReviewQueuePage::class, 'resendService'))->invoke($page);

        self::assertInstanceOf(ConfirmationResendService::class, $service);
        self::assertSame($context->confirmationResendService(), $service, 'The page must share the one service.');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryServiceIsBuiltOnce(): void
    {
        $context = self::context();
        $checked = 0;

        foreach ((new ReflectionClass(Context::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $getter) {
            if ($getter->isStatic() || $getter->isConstructor() || $getter->getNumberOfParameters() > 0) {
                continue;
            }

            $first = $getter->invoke($context);

            if (is_object($first)) {
                self::assertSame($first, $getter->invoke($context), $getter->getName() . '() built twice.');
                $checked++;
            }
        }

        self::assertGreaterThan(80, $checked);
    }

    /**
     * Review finding: the mailbox polling job is built at plugin load, so a malformed wp-config constant must
     * log and mean "trust nobody", never throw and take the whole site down.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function malformedTrustedAuthservIds(): iterable
    {
        yield 'a string instead of a list' => ['mx.example.test'];
        yield 'a non-string id' => [[42]];
        yield 'an invalid id' => [['not a valid id!']];
        yield 'a map, not a list' => [['host' => 'mx.example.test']];
    }

    #[DataProvider('malformedTrustedAuthservIds')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAMalformedTrustedAuthservIdsConstantIsLoggedAndTrustsNobodyInsteadOfThrowing(mixed $value): void
    {
        $log = tempnam(sys_get_temp_dir(), 'adct-authserv-');
        ini_set('error_log', $log);
        define('ADCT_PI_TRUSTED_AUTHSERV_IDS', $value);
        $context = self::context();

        $job = $context->mailboxPollingJob();

        self::assertSame($job, $context->mailboxPollingJob());
        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertSame(1, substr_count($logged, 'ADCT_PI_TRUSTED_AUTHSERV_IDS must be a list'), 'Logged once.');
        $parser = (new ReflectionMethod(Context::class, 'authenticationResultsParser'))->invoke(null);
        $trusted = (new ReflectionClass($parser))->getProperty('trustedAuthservIds')->getValue($parser);
        self::assertSame([], $trusted, 'No authserv-id is trusted after the fallback.');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAValidTrustedAuthservIdsListStillBuildsQuietly(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'adct-authserv-');
        ini_set('error_log', $log);
        define('ADCT_PI_TRUSTED_AUTHSERV_IDS', ['mx.example.test']);

        self::context()->mailboxPollingJob();

        self::assertSame('', (string) file_get_contents($log));
        unlink($log);
    }

    private static function context(): Context
    {
        require_once dirname(__DIR__) . '/Support/WordPressStubs.php';

        // Repositories read the table prefix on construction.
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
        };

        return new Context(dirname(__DIR__, 2) . '/adct-parish-intake.php');
    }
}
