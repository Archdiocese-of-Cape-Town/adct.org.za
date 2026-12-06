<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review;

use ADCT\ParishIntake\Review\FrontEndApprovalQueue;
use ADCT\ParishIntake\Review\ReviewQueuePage;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Every POST handler on the review screens is reachable: WordPress only runs a form posted to
 * admin-post.php through the `admin_post_<action>` hook, so a handler hooked under its bare action
 * name never fires. The promote-source route was hooked that way, so "Publish this file with the
 * event" did nothing.
 */
final class ReviewHooksTest extends TestCase
{
    /** @return iterable<string, array{class-string, string}> */
    public static function handlers(): iterable
    {
        foreach ([ReviewQueuePage::class => '$page', FrontEndApprovalQueue::class => '$queue'] as $class => $variable) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (str_starts_with($method->getName(), 'handle')) {
                    yield $class . '::' . $method->getName() => [$variable, $method->getName()];
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('handlers')]
    public function testEveryHandlerIsHookedUnderAdminPost(string $variable, string $handler): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/WordPress/LegacyModule.php');
        $pattern = '/\$this->hook\(([^;]*?), ' . preg_quote($variable, '/') . ", '" . $handler . "'\);/";

        self::assertSame(1, preg_match($pattern, $source, $hook), $handler . ' is not hooked at all.');
        self::assertStringStartsWith("'admin_post_", $hook[1], $handler . ' is hooked without the admin_post_ prefix.');
    }
}
