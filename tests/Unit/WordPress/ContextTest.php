<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\WordPress;

use ADCT\ParishIntake\Core\Mail\ConfirmationEmailResendService;
use ADCT\ParishIntake\WordPress\Admin\ReviewQueuePage;
use ADCT\ParishIntake\WordPress\Context;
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

        self::assertInstanceOf(ConfirmationEmailResendService::class, $service);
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

    private static function context(): Context
    {
        require_once dirname(__DIR__, 2) . '/Support/WordPressStubs.php';

        // Repositories read the table prefix on construction.
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
        };

        return new Context(dirname(__DIR__, 3) . '/adct-parish-intake.php');
    }
}
