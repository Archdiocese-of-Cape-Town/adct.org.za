<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use Closure;
use RuntimeException;

/**
 * Parish contact links: one row per (parish, address), with trust shared by every row of an address. Writes to
 * one address are serialised by a named lock on that address.
 */
class ParishContactRepository extends DirectoryRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_parish_contacts';
    private const COLUMNS = 'id, parish_id, email, display_name, role_label, trust, verified_at, suggested_parish_id, '
        . 'suggestion_source, receives_reminders, last_seen_at, created_at, updated_at';
    private const UPSERT = ' ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), role_label = VALUES(role_label), '
        . 'trust = VALUES(trust), verified_at = VALUES(verified_at), receives_reminders = VALUES(receives_reminders), '
        . 'updated_at = VALUES(updated_at)';
    private const LOCK_WAIT_SECONDS = 5;

    /** Adds a verified office address unless the link exists; an existing link's trust is never touched. */
    public function insertVerifiedIfMissing(int $parishId, string $email, string $verifiedAt): bool
    {
        if ($parishId < 1) {
            throw new RuntimeException('A parish ID is required when adding an office contact.');
        }
        $email = strtolower(trim($email));

        return $this->withEmailLock($email, fn (): bool => $this->changed($this->write($this->database->prepare(
            'INSERT INTO ' . $this->tableName() . ' (parish_id, email, trust, verified_at, created_at, updated_at) '
            . "VALUES (%d, %s, 'verified', %s, %s, %s) ON DUPLICATE KEY UPDATE id = id",
            $parishId,
            $email,
            $verifiedAt,
            $verifiedAt,
            $verifiedAt
        ), 'save the parish office contact')) > 0);
    }

    /** @return array<int, array<string, mixed>> */
    public function findByEmail(string $email): array
    {
        return $this->fetchRows($this->database->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->tableName() . ' WHERE email = %s ORDER BY parish_id ASC, id ASC',
            $email
        ));
    }

    /** A learned sender: an unlinked (parish 0) pending row, keeping any earlier suggestion. */
    public function savePendingSender(string $email, ?int $suggestedParishId, ?string $source, string $timestamp): void
    {
        $this->changed($this->write($this->database->prepare(
            'INSERT INTO ' . $this->tableName() . ' (parish_id, email, trust, suggested_parish_id, suggestion_source, '
            . "receives_reminders, created_at, updated_at) VALUES (0, %s, 'pending', "
            . ($suggestedParishId === null ? 'NULL' : '%d') . ', ' . ($source === null ? 'NULL' : '%s')
            . ', 0, %s, %s) ON DUPLICATE KEY UPDATE id = id',
            ...[$email, ...($suggestedParishId === null ? [] : [$suggestedParishId]), ...($source === null ? [] : [$source]), $timestamp, $timestamp]
        ), 'learn pending sender'));
    }

    /** @return array<string, mixed>|null */
    public function findLink(int $contactId, int $parishId): ?array
    {
        return $contactId < 1 || $parishId < 1 ? null : $this->fetchRow($this->database->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->tableName() . ' WHERE id = %d AND parish_id = %d LIMIT 1',
            $contactId,
            $parishId
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function findForParish(int $parishId): array
    {
        return $parishId < 1 ? [] : $this->fetchRows($this->database->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->tableName() . ' WHERE parish_id = %d ORDER BY email ASC, id ASC',
            $parishId
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function findAllForDirectory(): array
    {
        return $this->fetchRows('SELECT id, parish_id, email, trust FROM ' . $this->tableName() . ' ORDER BY email ASC, parish_id ASC, id ASC');
    }

    public function saveLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): void {
        $this->withEmailLock($email, function () use ($parishId, $email, $displayName, $roleLabel, $receivesReminders, $trust, $verifiedAt, $timestamp): void {
            self::assertLink($parishId, $trust);
            $this->changed($this->write($this->database->prepare(
                'INSERT INTO ' . $this->tableName() . ' (parish_id, email, display_name, role_label, trust, verified_at, '
                . 'receives_reminders, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, '
                . ($verifiedAt === null ? 'NULL' : '%s') . ', %d, %s, %s)' . self::UPSERT,
                ...[$parishId, $email, $displayName, $roleLabel, $trust, ...($verifiedAt === null ? [] : [$verifiedAt]),
                    $receivesReminders ? 1 : 0, $timestamp, $timestamp]
            ), 'save parish contact'));
        });
    }

    /** Links an address as pending only while no row of it carries a trust decision; returns 0 when one does. */
    public function savePendingLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $timestamp
    ): int {
        if ($parishId < 1) {
            throw new RuntimeException('A parish ID is required when saving a contact.');
        }
        $email = strtolower(trim($email));

        return $this->withEmailLock($email, function () use ($parishId, $email, $displayName, $roleLabel, $receivesReminders, $timestamp): int {
            $table = $this->tableName();
            foreach ($this->fetchRows($this->database->prepare("SELECT id, parish_id, trust FROM {$table} WHERE email = %s FOR UPDATE", $email)) as $row) {
                if ((string) ($row['trust'] ?? '') !== SenderTrust::UNKNOWN) {
                    return 0;
                }
            }
            $saved = $this->write($this->database->prepare(
                "INSERT INTO {$table} (parish_id, email, display_name, role_label, trust, verified_at, receives_reminders, "
                . 'created_at, updated_at) VALUES (%d, %s, %s, %s, %s, NULL, %d, %s, %s)' . self::UPSERT,
                $parishId,
                $email,
                $displayName,
                $roleLabel,
                SenderTrust::PENDING,
                $receivesReminders ? 1 : 0,
                $timestamp,
                $timestamp
            ), 'save pending parish contact');
            $trusted = $this->write($this->database->prepare(
                "UPDATE {$table} SET trust = %s, verified_at = NULL, updated_at = %s WHERE email = %s",
                SenderTrust::PENDING,
                $timestamp,
                $email
            ), 'update pending sender trust');

            return $this->changed(max($saved, $trusted));
        });
    }

    public function updateLink(
        int $contactId,
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $trust,
        ?string $verifiedAt,
        string $timestamp
    ): int {
        return $this->withEmailLock($email, function () use ($contactId, $parishId, $email, $displayName, $roleLabel, $receivesReminders, $trust, $verifiedAt, $timestamp): int {
            if ($contactId < 1) {
                throw new RuntimeException('A parish contact ID is required.');
            }
            self::assertLink($parishId, $trust);

            // A new address drops the old person's My events account (set first: MySQL reads the old email here).
            return $this->changed($this->write($this->database->prepare(
                'UPDATE ' . $this->tableName() . ' SET wp_user_id = IF(email = %s, wp_user_id, NULL), email = %s, display_name = %s, role_label = %s, trust = %s, verified_at = '
                . ($verifiedAt === null ? 'NULL' : '%s') . ', receives_reminders = %d, updated_at = %s WHERE id = %d AND parish_id = %d',
                ...[$email, $email, $displayName, $roleLabel, $trust, ...($verifiedAt === null ? [] : [$verifiedAt]),
                    $receivesReminders ? 1 : 0, $timestamp, $contactId, $parishId]
            ), 'update parish contact'));
        });
    }

    public function deleteLink(int $contactId, int $parishId): int
    {
        return $contactId < 1 || $parishId < 0 ? 0 : $this->changed($this->write($this->database->prepare(
            'DELETE FROM ' . $this->tableName() . ' WHERE id = %d AND parish_id = %d',
            $contactId,
            $parishId
        ), 'remove parish contact'));
    }

    /** ADR 0029: ties every parish link of an address to its My events account. */
    public function linkAccount(string $email, int $userId, string $timestamp): int
    {
        // Not a directory change: the parsing snapshot never reads the account.
        return $userId < 1 ? 0 : $this->write($this->database->prepare(
            'UPDATE ' . $this->tableName() . ' SET wp_user_id = %d, updated_at = %s WHERE email = %s',
            $userId,
            $timestamp,
            $email
        ), 'link parish contact account');
    }

    public function setTrustForEmail(string $email, string $trust, ?string $verifiedAt, string $timestamp): int
    {
        return $this->withEmailLock($email, function () use ($email, $trust, $verifiedAt, $timestamp): int {
            if (! SenderTrust::isValid($trust)) {
                throw new RuntimeException('The sender trust state is not valid.');
            }

            return $this->changed($this->write($this->database->prepare(
                'UPDATE ' . $this->tableName() . ' SET trust = %s, verified_at = ' . ($verifiedAt === null ? 'NULL' : '%s')
                . ', updated_at = %s WHERE email = %s',
                ...[$trust, ...($verifiedAt === null ? [] : [$verifiedAt]), $timestamp, $email]
            ), 'update sender trust'));
        });
    }

    /**
     * One row per address: email, its trust and how many distinct trust states its rows carry (always 1 when consistent).
     *
     * @param array<string, mixed> $filters search, trust
     * @return array<int, array<string, mixed>>
     */
    public function findSenderAddresses(array $filters, int $limit, int $offset): array
    {
        [$where, $arguments] = $this->senderWhere($filters);

        return $this->fetchRows($this->database->prepare(
            'SELECT c.email, MIN(c.trust) AS trust, COUNT(DISTINCT c.trust) AS trust_count FROM ' . $this->tableName()
            . " c{$where} GROUP BY c.email ORDER BY c.email ASC LIMIT %d OFFSET %d",
            ...[...$arguments, max(1, min(100, $limit)), max(0, $offset)]
        ));
    }

    /** @param array<string, mixed> $filters */
    public function countSenders(array $filters): int
    {
        [$where, $arguments] = $this->senderWhere($filters);
        $query = 'SELECT COUNT(DISTINCT c.email) AS total FROM ' . $this->tableName() . " c{$where}";

        return (int) ($this->fetchRow($arguments === [] ? $query : $this->database->prepare($query, ...$arguments))['total'] ?? 0);
    }

    /**
     * @param list<string> $emails
     * @return array<int, array<string, mixed>> each link with parish_name and suggested_parish_name
     */
    public function findSenderLinksByEmails(array $emails): array
    {
        $emails = array_values(array_unique($emails));
        if ($emails === []) {
            return [];
        }
        $parishes = $this->database->prefix() . 'adct_pi_parishes';

        return $this->fetchRows($this->database->prepare(
            'SELECT c.id, c.parish_id, c.email, c.display_name, c.role_label, c.trust, c.verified_at, c.receives_reminders, '
            . 'c.suggested_parish_id, c.suggestion_source, sp.name AS suggested_parish_name, p.name AS parish_name FROM '
            . $this->tableName() . " c LEFT JOIN {$parishes} p ON p.id = c.parish_id LEFT JOIN {$parishes} sp ON sp.id = c.suggested_parish_id "
            . 'WHERE c.email IN (' . implode(', ', array_fill(0, count($emails), '%s')) . ') ORDER BY c.email ASC, p.name ASC, c.id ASC',
            ...$emails
        ));
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function withEmailLock(string $email, Closure $work): mixed
    {
        $lock = 'adct_pi_pc_' . substr(hash('sha256', strtolower(trim($email))), 0, 40);
        $row = $this->fetchRow($this->database->prepare('SELECT GET_LOCK(%s, %d) AS acquired', $lock, self::LOCK_WAIT_SECONDS));
        if ($row === null || ($row['acquired'] ?? null) === null || ! in_array((int) $row['acquired'], [0, 1], true)) {
            throw new RuntimeException('The parish contact database lock failed.');
        }
        if ((int) $row['acquired'] !== 1) {
            throw new RuntimeException('The parish contact database lock is unavailable.');
        }
        try {
            return $work();
        } finally {
            if ((int) ($this->fetchRow($this->database->prepare('SELECT RELEASE_LOCK(%s) AS released', $lock))['released'] ?? 0) !== 1) {
                throw new RuntimeException('The parish contact database lock could not be released.');
            }
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<string>}
     */
    private function senderWhere(array $filters): array
    {
        $conditions = [];
        $arguments = [];
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $conditions[] = '(c.email LIKE %s OR c.display_name LIKE %s OR c.role_label LIKE %s)';
            array_push($arguments, ...array_fill(0, 3, '%' . $this->database->escapeLike($search) . '%'));
        }
        $trust = trim((string) ($filters['trust'] ?? ''));
        if ($trust !== '') {
            if (! SenderTrust::isValid($trust)) {
                throw new RuntimeException('The sender trust filter is not valid.');
            }
            $conditions[] = 'c.trust = %s';
            $arguments[] = $trust;
        }

        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $arguments];
    }

    private static function assertLink(int $parishId, string $trust): void
    {
        if ($parishId < 1) {
            throw new RuntimeException('A parish ID is required when saving a contact.');
        }
        if (! SenderTrust::isValid($trust)) {
            throw new RuntimeException('The sender trust state is not valid.');
        }
    }
}
