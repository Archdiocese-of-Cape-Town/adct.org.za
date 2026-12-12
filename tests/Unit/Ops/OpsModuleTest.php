<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Ops;

use ADCT\ParishIntake\Ops\OpsModule;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Pins the portal-role behaviour OpsModule took over from the old LegacyModule.
 *
 * Each test runs in its own process, and the WordPress functions it needs are declared there in setUp(), so
 * nothing leaks into the main test process. current_user_can() and error_log() reach these through ops_stub().
 */
#[RunTestsInSeparateProcesses]
final class OpsModuleTest extends TestCase
{
    protected function setUp(): void
    {
        eval(<<<'PHP'
            namespace {
                class WP_User
                {
                    public function __construct(public int $ID = 0, public array $roles = []) {}
                }
                define('DAY_IN_SECONDS', 86400);
                function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['ops_caps'] ?? [], true); }
            }
            namespace ADCT\ParishIntake\Ops {
                function get_userdata(int $id): ?\WP_User { return $GLOBALS['ops_users'][$id] ?? null; }
                function wp_get_current_user(): \WP_User { return $GLOBALS['ops_current'] ?? new \WP_User(); }
            }
            PHP);
    }

    public function testPortalUsersGetTheLongCookieAndOthersKeepTheWordPressDefault(): void
    {
        $GLOBALS['ops_users'] = [
            1 => new \WP_User(1, ['parish_contact']),
            2 => new \WP_User(2, ['deanery_approver']),
            3 => new \WP_User(3, ['editor']),
        ];
        $module = new OpsModule();

        self::assertSame(365 * 86400, $module->authCookieExpiration(172800, 1));
        self::assertSame(365 * 86400, $module->authCookieExpiration(172800, 2, true));
        self::assertSame(172800, $module->authCookieExpiration(172800, 3));
        self::assertSame(172800, $module->authCookieExpiration(172800, 99));
    }

    public function testAnInvalidLifetimeConstantFallsBackToTheDefaultAndIsLogged(): void
    {
        define('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', 'zero');
        $GLOBALS['ops_users'] = [1 => new \WP_User(1, ['parish_contact'])];

        self::assertSame(365 * 86400, (new OpsModule())->authCookieExpiration(60, 1));
        self::assertStringContainsString('Ignoring ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', implode("\n", $GLOBALS['adct_ops_log'] ?? []));
    }

    public function testAValidLifetimeConstantIsHonoured(): void
    {
        define('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', 30);
        $GLOBALS['ops_users'] = [1 => new \WP_User(1, ['deanery_approver'])];

        self::assertSame(30 * 86400, (new OpsModule())->authCookieExpiration(60, 1));
    }

    public function testTheAdminBarIsHiddenOnlyForPortalUsersWithoutEditingRights(): void
    {
        $module = new OpsModule();

        $GLOBALS['ops_current'] = new \WP_User(1, ['parish_contact']);
        $GLOBALS['ops_caps'] = [];
        self::assertFalse($module->hideAdminBarForPortalRoles(true));

        $GLOBALS['ops_caps'] = ['edit_posts'];
        self::assertTrue($module->hideAdminBarForPortalRoles(true));

        $GLOBALS['ops_current'] = new \WP_User(2, ['subscriber']);
        $GLOBALS['ops_caps'] = [];
        self::assertTrue($module->hideAdminBarForPortalRoles(true));
        self::assertFalse($module->hideAdminBarForPortalRoles(false));
    }
}
