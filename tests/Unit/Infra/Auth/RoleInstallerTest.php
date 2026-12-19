<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Auth {
    /** A role store over $GLOBALS['adct_test_roles']: role => ['label' => string, 'caps' => cap => true]. */
    final class FakeRole
    {
        public function __construct(private string $name)
        {
        }

        public function has_cap(string $capability): bool
        {
            return isset($GLOBALS['adct_test_roles'][$this->name]['caps'][$capability]);
        }

        public function add_cap(string $capability): void
        {
            if (! in_array($capability, $GLOBALS['adct_test_roles_refuse'] ?? [], true)) {
                $GLOBALS['adct_test_roles'][$this->name]['caps'][$capability] = true;
            }
        }
    }

    function get_role(string $role): ?FakeRole
    {
        return isset($GLOBALS['adct_test_roles'][$role]) ? new FakeRole($role) : null;
    }

    function add_role(string $role, string $label, array $capabilities): void
    {
        $GLOBALS['adct_test_roles'][$role] = ['label' => $label, 'caps' => $capabilities];
    }

    function get_option(string $option, mixed $default = false): mixed
    {
        return $GLOBALS['adct_test_role_options'][$option] ?? $default;
    }

    function update_option(string $option, mixed $value, mixed $autoload = null): bool
    {
        $GLOBALS['adct_test_role_options'][$option] = $value;
        return true;
    }
}

namespace ADCT\ParishIntake\Tests\Unit\Infra\Auth {
    use ADCT\ParishIntake\Core\Auth\Capabilities;
    use ADCT\ParishIntake\Infra\Auth\RoleInstaller;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;

    final class RoleInstallerTest extends TestCase
    {
        protected function setUp(): void
        {
            $GLOBALS['adct_test_roles'] = [
                'administrator' => ['label' => 'Administrator', 'caps' => ['manage_options' => true]],
                'editor' => ['label' => 'Editor', 'caps' => ['edit_posts' => true]],
            ];
            $GLOBALS['adct_test_role_options'] = [];
            $GLOBALS['adct_test_roles_refuse'] = [];
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['adct_test_roles'], $GLOBALS['adct_test_role_options'], $GLOBALS['adct_test_roles_refuse']);
        }

        public function testAddsMissingCapabilitiesAndCreatesCustomRoles(): void
        {
            (new RoleInstaller())->install();

            foreach (Capabilities::all() as $capability) {
                self::assertTrue(self::has('administrator', $capability));
            }
            self::assertTrue(self::has('editor', Capabilities::REVIEW));
            self::assertFalse(self::has('editor', Capabilities::MANAGE_SETTINGS));
            self::assertFalse(self::has('editor', Capabilities::APPROVE_DEANERY));
            foreach (Capabilities::customRoleLabels() as $role => $label) {
                self::assertSame($label, $GLOBALS['adct_test_roles'][$role]['label']);
            }
            foreach (Capabilities::roleCapabilities() as $role => $capabilities) {
                foreach ($capabilities as $capability) {
                    self::assertTrue(self::has($role, $capability), $role . ' ' . $capability);
                }
            }
            self::assertFalse(self::has('deanery_approver', Capabilities::PUBLISH_EVENTS));
            self::assertSame(RoleInstaller::CURRENT_VERSION, $GLOBALS['adct_test_role_options'][RoleInstaller::VERSION_OPTION]);
        }

        public function testInstallIsIdempotentAndNeverRemovesACapability(): void
        {
            $GLOBALS['adct_test_roles']['administrator']['caps']['site_specific'] = true;
            (new RoleInstaller())->install();
            $installed = $GLOBALS['adct_test_roles'];
            (new RoleInstaller())->install();

            self::assertSame($installed, $GLOBALS['adct_test_roles']);
            self::assertTrue(self::has('administrator', 'site_specific'));
            self::assertTrue(self::has('editor', 'edit_posts'));
        }

        public function testAUpgradeRunsOnlyWhenTheStoredVersionIsOutOfDate(): void
        {
            $installer = new RoleInstaller();

            self::assertTrue($installer->upgradeIfNeeded());
            self::assertFalse($installer->upgradeIfNeeded());

            unset($GLOBALS['adct_test_roles']['adct_pi_intake_reviewer']['caps'][Capabilities::VIEW_REPORTS]);
            $GLOBALS['adct_test_role_options'][RoleInstaller::VERSION_OPTION] = 2;

            self::assertTrue($installer->upgradeIfNeeded());
            self::assertTrue(self::has('adct_pi_intake_reviewer', Capabilities::VIEW_REPORTS));
        }

        public function testADeletedBuiltInRoleIsLeftAlone(): void
        {
            unset($GLOBALS['adct_test_roles']['editor']);

            (new RoleInstaller())->install();

            self::assertArrayNotHasKey('editor', $GLOBALS['adct_test_roles']);
        }

        public function testACapabilityThatDoesNotStickIsAnError(): void
        {
            $GLOBALS['adct_test_roles_refuse'] = [Capabilities::REVIEW];

            $this->expectException(RuntimeException::class);
            (new RoleInstaller())->install();
        }

        private static function has(string $role, string $capability): bool
        {
            return isset($GLOBALS['adct_test_roles'][$role]['caps'][$capability]);
        }
    }
}
