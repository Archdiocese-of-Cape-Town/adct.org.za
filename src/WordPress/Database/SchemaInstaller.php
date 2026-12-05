<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\WordPress\Database;

use ADCT\ParishIntake\Core\Database\SchemaDefinitions;
use RuntimeException;
use Throwable;

/**
 * Installs the one canonical schema (ADR 0026). There is no migration chain
 * before the first release: an older pre-release database is reported, never altered.
 * Versions from the last chain version up to the previous baseline get dbDelta re-applied.
 */
final class SchemaInstaller
{
    public const VERSION_OPTION = 'adct_pi_db_version';
    public const ERROR_OPTION = 'adct_pi_db_migration_error';

    /** The last version of the retired step-by-step chain; its schema equals the baseline. */
    private const LAST_CHAIN_VERSION = 11;

    public function __construct(private readonly DatabaseConnectionInterface $database)
    {
    }

    public function run(): bool
    {
        $stored = $this->storedVersion();

        if ($stored === SchemaDefinitions::VERSION) {
            return true;
        }

        if ($stored > SchemaDefinitions::VERSION) {
            $this->reportFailure(sprintf(
                'This database was created by a newer build of Parish Intake (schema version %d; this build uses %d). '
                . 'Install that build again; downgrading is not supported.',
                $stored,
                SchemaDefinitions::VERSION
            ));

            return false;
        }

        if ($stored !== 0 && $stored < self::LAST_CHAIN_VERSION) {
            $this->reportFailure(sprintf(
                'This database was created by an older pre-release build of Parish Intake (schema version %d). '
                . 'Install the plugin on a fresh database; pre-release databases are not upgraded (ADR 0026).',
                $stored
            ));

            return false;
        }

        try {
            foreach (SchemaDefinitions::statements() as $statement) {
                $this->install($statement);
            }
        } catch (Throwable $failure) {
            error_log('ADCT Parish Intake schema install failed: ' . $failure->getMessage());
            $this->reportFailure(
                'The Parish Intake database tables could not be created. Check the PHP error log or contact your site administrator.'
            );

            return false;
        }

        update_option(self::VERSION_OPTION, SchemaDefinitions::VERSION, false);
        delete_option(self::ERROR_OPTION);

        return true;
    }

    private function storedVersion(): int
    {
        $version = get_option(self::VERSION_OPTION, 0);

        return is_int($version) || (is_string($version) && ctype_digit($version)) ? (int) $version : 0;
    }

    private function install(string $sqlTemplate): void
    {
        if (! function_exists('dbDelta')) {
            if (! defined('ABSPATH')) {
                throw new RuntimeException('WordPress upgrade helpers are unavailable.');
            }

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $sql = str_replace(
            ['{table_prefix}', '{charset_collate}'],
            [$this->database->prefix(), $this->database->charsetCollate()],
            $sqlTemplate
        );

        $this->database->clearLastError();
        dbDelta($sql);
        $error = $this->database->lastError();

        if ($error !== '') {
            throw new RuntimeException('dbDelta failed: ' . $error);
        }
    }

    private function reportFailure(string $message): void
    {
        update_option(self::ERROR_OPTION, $message, false);
    }
}
