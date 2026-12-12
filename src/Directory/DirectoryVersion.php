<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use RuntimeException;

/** The non-autoloaded counter every parish, venue and contact write advances, keying the snapshot cache. */
class DirectoryVersion
{
    public const OPTION = 'adct_pi_directory_version';

    public function __construct(private DatabaseConnection $database)
    {
    }

    public function current(): int
    {
        $value = get_option(self::OPTION, '0');
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (! is_string($value) || preg_match('/^\d+$/D', $value) !== 1) {
            throw new RuntimeException('The stored directory version is invalid.');
        }

        return (int) $value;
    }

    /** Atomic increment: two concurrent writers can never both leave the old version in place. */
    public function bump(): int
    {
        $this->database->clearLastError();
        $result = $this->database->query($this->database->prepare(
            'INSERT INTO ' . $this->database->prefix() . "options (option_name, option_value, autoload) VALUES (%s, '1', 'no') "
            . 'ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1',
            self::OPTION
        ));
        if ($result === false || $result === 0 || $this->database->lastError() !== '') {
            throw new RuntimeException('The directory version could not be incremented: ' . $this->database->lastError());
        }
        foreach ([self::OPTION, 'alloptions', 'notoptions'] as $key) {
            wp_cache_delete($key, 'options');
        }

        return $this->current();
    }
}
