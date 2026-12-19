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
                    public string $user_email = '';
                    public function __construct(public int $ID = 0, public array $roles = [], public array $caps = []) {}
                }
                define('DAY_IN_SECONDS', 86400);
                function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['ops_caps'] ?? [], true); }
                function user_can(\WP_User $user, string $cap): bool
                {
                    $byRole = ['deanery_approver' => ['adct_pi_approve_deanery'], 'editor' => ['edit_posts'], 'administrator' => ['edit_posts', 'manage_options']];
                    foreach ($user->roles as $role) {
                        if (in_array($cap, $byRole[$role] ?? [], true)) {
                            return true;
                        }
                    }

                    return isset($user->caps[$cap]);
                }
            }
            namespace ADCT\ParishIntake\Ops {
                function get_userdata(int $id): ?\WP_User { return $GLOBALS['ops_users'][$id] ?? null; }
                function wp_get_current_user(): \WP_User { return $GLOBALS['ops_current'] ?? new \WP_User(); }
                function get_current_user_id(): int { return (int) (($GLOBALS['ops_current'] ?? null)?->ID ?? 0); }
            }
            PHP);
    }

    public function testParishContactsGetAYearApproversAMonthAndOthersKeepTheWordPressDefault(): void
    {
        $GLOBALS['ops_users'] = [
            1 => new \WP_User(1, ['parish_contact']),
            2 => new \WP_User(2, ['deanery_approver']),
            3 => new \WP_User(3, ['editor']),
            4 => new \WP_User(4, ['parish_contact', 'deanery_approver']),
        ];
        $module = new OpsModule();

        self::assertSame(365 * 86400, $module->authCookieExpiration(172800, 1));
        self::assertSame(30 * 86400, $module->authCookieExpiration(172800, 2, true));
        self::assertSame(172800, $module->authCookieExpiration(172800, 3));
        self::assertSame(172800, $module->authCookieExpiration(172800, 99));
        // Approval power decides: a dean who is also a parish contact gets the shorter session.
        self::assertSame(30 * 86400, $module->authCookieExpiration(172800, 4));
    }

    /** Review finding: staff who also hold a portal role, or a direct capability, keep the WordPress default. */
    public function testStaffWithAPortalRoleKeepTheWordPressDefault(): void
    {
        $GLOBALS['ops_users'] = [
            1 => new \WP_User(1, ['administrator', 'parish_contact']),
            2 => new \WP_User(2, ['editor', 'deanery_approver']),
            3 => new \WP_User(3, ['parish_contact'], ['parish_contact' => true, 'edit_posts' => true]),
        ];
        $module = new OpsModule();

        foreach ([1, 2, 3] as $userId) {
            self::assertSame(172800, $module->authCookieExpiration(172800, $userId, true));
        }
    }

    public function testAnInvalidLifetimeConstantFallsBackToTheDefaultAndIsLogged(): void
    {
        define('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', 'zero');
        define('ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS', -3);
        $GLOBALS['ops_users'] = [1 => new \WP_User(1, ['parish_contact']), 2 => new \WP_User(2, ['deanery_approver'])];

        self::assertSame(365 * 86400, (new OpsModule())->authCookieExpiration(60, 1));
        self::assertSame(30 * 86400, (new OpsModule())->authCookieExpiration(60, 2));
        $log = implode("\n", $GLOBALS['adct_ops_log'] ?? []);
        self::assertStringContainsString('Ignoring ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', $log);
        self::assertStringContainsString('Ignoring ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS', $log);
    }

    public function testEachLifetimeConstantIsHonouredForItsOwnRoleOnly(): void
    {
        define('ADCT_PI_AUTH_COOKIE_LIFETIME_DAYS', 90);
        define('ADCT_PI_APPROVER_COOKIE_LIFETIME_DAYS', 7);
        $GLOBALS['ops_users'] = [1 => new \WP_User(1, ['parish_contact']), 2 => new \WP_User(2, ['deanery_approver'])];

        self::assertSame(90 * 86400, (new OpsModule())->authCookieExpiration(60, 1));
        self::assertSame(7 * 86400, (new OpsModule())->authCookieExpiration(60, 2));
    }

    /** Review finding: an account's email is its scope key, so a portal-only account may not change it for itself. */
    public function testAPortalOnlyAccountCanNotChangeItsOwnEmailButAnAdministratorCan(): void
    {
        $contact = new \WP_User(1, ['parish_contact']);
        $contact->user_email = 'office@example.test';
        $staff = new \WP_User(2, ['editor', 'parish_contact']);
        $staff->user_email = 'staff@example.test';
        $admin = new \WP_User(9, ['administrator']);
        $GLOBALS['ops_users'] = [1 => $contact, 2 => $staff, 9 => $admin];
        $module = new OpsModule();
        $change = ['user_email' => 'office@parish-y.test', 'display_name' => 'New name'];

        $GLOBALS['ops_current'] = $contact;
        $own = $module->keepPortalAccountEmail($change, true, 1);
        self::assertSame('office@example.test', $own['user_email'], 'The stored address is kept.');
        self::assertSame('New name', $own['display_name'], 'Other fields still save.');

        $GLOBALS['ops_current'] = $admin;
        self::assertSame($change, $module->keepPortalAccountEmail($change, true, 1), 'An administrator may edit a contact.');

        $GLOBALS['ops_current'] = $staff;
        self::assertSame(['user_email' => 'x@example.test'], $module->keepPortalAccountEmail(['user_email' => 'x@example.test'], true, 2), 'Staff keep their own rights.');

        $GLOBALS['ops_current'] = $contact;
        self::assertSame($change, $module->keepPortalAccountEmail($change, false, null), 'Creating an account is not a change.');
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
