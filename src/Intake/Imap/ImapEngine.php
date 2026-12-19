<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

use RuntimeException;

/**
 * Finds directorytree/imapengine classes by name (ADR 0024): prefixed in a release, plain in development.
 */
final class ImapEngine
{
    private const NAMESPACES = [
        'ADCT\\ParishIntake\\Dependencies\\DirectoryTree\\ImapEngine\\',
        'DirectoryTree\\ImapEngine\\',
    ];

    /** @return class-string */
    public static function className(string $relativeName): string
    {
        foreach (self::NAMESPACES as $namespace) {
            $class = $namespace . $relativeName;

            if (class_exists($class) || interface_exists($class)) {
                return $class;
            }
        }

        throw new RuntimeException('The IMAP library (directorytree/imapengine) is not available.');
    }

    /** Points a local name at a library class or interface, so our code can extend or implement it. */
    public static function alias(string $relativeName, string $alias): void
    {
        if (! class_exists($alias, false) && ! interface_exists($alias, false)) {
            class_alias(self::className($relativeName), $alias);
        }
    }
}
