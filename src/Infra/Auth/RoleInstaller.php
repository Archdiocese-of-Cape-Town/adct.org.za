<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Auth;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use RuntimeException;

/** Creates the plugin's roles and adds its capabilities, never removing any; versioned so upgrades re-run it. */
final class RoleInstaller
{
    public const CURRENT_VERSION = 3;
    public const VERSION_OPTION = 'adct_pi_roles_version';

    public function install(): void
    {
        $labels = Capabilities::customRoleLabels();
        foreach (Capabilities::roleCapabilities() as $role => $capabilities) {
            if (isset($labels[$role]) && get_role($role) === null) {
                add_role($role, $labels[$role], array_fill_keys($capabilities, true));
                if (get_role($role) === null) {
                    throw new RuntimeException('Could not create Parish Intake role: ' . $role);
                }
            }
            // A built-in role a site has deleted is left alone.
            $object = get_role($role);
            foreach ($object === null ? [] : $capabilities as $capability) {
                if (! $object->has_cap($capability)) {
                    $object->add_cap($capability);
                    if (! $object->has_cap($capability)) {
                        throw new RuntimeException('Could not add capability ' . $capability . ' to role ' . $role);
                    }
                }
            }
        }
        if (self::version() < self::CURRENT_VERSION
            && ! update_option(self::VERSION_OPTION, self::CURRENT_VERSION, false)
            && self::version() < self::CURRENT_VERSION) {
            throw new RuntimeException('Could not save the Parish Intake roles version.');
        }
    }

    public function upgradeIfNeeded(): bool
    {
        if (self::version() >= self::CURRENT_VERSION) {
            return false;
        }
        $this->install();
        return true;
    }

    private static function version(): int
    {
        return max(0, (int) get_option(self::VERSION_OPTION, 0));
    }
}
