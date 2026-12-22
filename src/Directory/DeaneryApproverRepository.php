<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Approval\ApproverSettings;
use ADCT\ParishIntake\Core\Directory\EmailAddress;
use ADCT\ParishIntake\Infra\Database\AbstractRepository;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Deanery approver assignments (ADR 0008): one row per (deanery, WordPress user), with its own approval address,
 * which may differ from the account's. A user holds the deanery_approver role exactly while they have an
 * active assignment.
 */
final class DeaneryApproverRepository extends AbstractRepository
{
    public const ROLE = 'deanery_approver';
    protected const TABLE_SUFFIX = 'adct_pi_deanery_approvers';

    protected const FIELD_FORMATS = [
        'deanery_id' => '%d', 'wp_user_id' => '%d', 'email' => '%s', 'label' => '%s', 'notify_mode' => '%s',
        'reminders_enabled' => '%d', 'active' => '%d', 'created_at' => '%s', 'updated_at' => '%s',
    ];

    /** @return array<int, array<string, mixed>> assignments with user_login, user_display_name and account_email */
    public function findForDeanery(int $deaneryId): array
    {
        self::assertIds($deaneryId);

        return $this->fetchRows($this->database->prepare(
            'SELECT a.*, u.user_login, u.display_name AS user_display_name, u.user_email AS account_email FROM '
            . $this->tableName() . ' a LEFT JOIN ' . $this->database->prefix() . 'users u ON u.ID = a.wp_user_id '
            . 'WHERE a.deanery_id = %d ORDER BY a.active DESC, a.label ASC, a.id ASC',
            $deaneryId
        ));
    }

    /** @return array<string, mixed>|null */
    public function findByDeaneryAndUser(int $deaneryId, int $wpUserId): ?array
    {
        self::assertIds($deaneryId, $wpUserId);

        return $this->fetchRow($this->database->prepare(
            'SELECT * FROM ' . $this->tableName() . ' WHERE deanery_id = %d AND wp_user_id = %d LIMIT 1',
            $deaneryId,
            $wpUserId
        ));
    }

    public function countActiveForUser(int $wpUserId): int
    {
        self::assertIds(1, $wpUserId);

        return (int) ($this->fetchRow($this->database->prepare(
            'SELECT COUNT(*) AS total FROM ' . $this->tableName() . ' WHERE wp_user_id = %d AND active = %d',
            $wpUserId,
            1
        ))['total'] ?? 0);
    }

    /**
     * The users whose live assignment (active, in an active deanery) uses this notice address. A list, so a
     * shared address is not hidden; an address can differ from the account email, so it is read from here.
     *
     * @return list<int>
     */
    public function findLiveWpUserIdsByNoticeEmail(string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (array $row): int => (int) ($row['wp_user_id'] ?? 0),
            $this->live('a.wp_user_id', 'a.email = %s', $email)
        )));
    }

    /**
     * Every live assignment of this user, read when the #169 notify-mode button is pressed so the rows that may
     * change are exactly the rows updated.
     *
     * @return list<array{id: int, deanery_id: int, notify_mode: string}>
     */
    public function findLiveAssignmentsForUser(int $wpUserId): array
    {
        self::assertIds(1, $wpUserId);

        return array_map(static fn (array $row): array => [
            'id' => (int) ($row['id'] ?? 0),
            'deanery_id' => (int) ($row['deanery_id'] ?? 0),
            'notify_mode' => (string) ($row['notify_mode'] ?? ''),
        ], $this->live('a.id, a.deanery_id, a.notify_mode', 'a.wp_user_id = %d', $wpUserId));
    }

    /** Inserts or updates the (deanery, user) assignment; returns its ID. */
    public function save(int $deaneryId, int $wpUserId, ApproverSettings $settings, string $timestamp): int
    {
        self::assertIds($deaneryId, $wpUserId);
        $values = ['deanery_id' => $deaneryId, 'wp_user_id' => $wpUserId] + self::values($settings, $timestamp);
        $existing = $this->findByDeaneryAndUser($deaneryId, $wpUserId);
        if ($existing === null) {
            return $this->insert($values + ['created_at' => $timestamp]);
        }
        $this->update((int) ($existing['id'] ?? 0), $values);

        return (int) ($existing['id'] ?? 0);
    }

    public function assignExistingUser(int $deaneryId, int $wpUserId, ApproverSettings $settings, string $timestamp): int
    {
        self::assertIds($deaneryId, $wpUserId);
        if (self::user($wpUserId) === null) {
            throw new DomainException('Choose an existing WordPress user.');
        }
        $assignmentId = $this->save($deaneryId, $wpUserId, $settings, $timestamp);
        $this->syncRole($wpUserId);

        return $assignmentId;
    }

    /** Creates a deanery_approver account with a random password (WordPress sends no email) and assigns it. */
    public function createUserAndAssign(
        int $deaneryId,
        string $userLogin,
        string $accountEmail,
        ApproverSettings $settings,
        string $timestamp
    ): int {
        self::assertIds($deaneryId);
        $userLogin = sanitize_user(trim($userLogin), true);
        if ($userLogin === '' || strlen($userLogin) > 60) {
            throw new InvalidArgumentException('Enter a WordPress username of no more than 60 characters.');
        }
        $accountEmail = EmailAddress::normalize($accountEmail);
        if (strlen($accountEmail) > 100) {
            throw new InvalidArgumentException('A WordPress account email must be no longer than 100 characters.');
        }
        if (username_exists($userLogin)) {
            throw new DomainException('That WordPress username is already in use.');
        }
        if (email_exists($accountEmail)) {
            throw new DomainException('That WordPress account email is already in use.');
        }
        if (get_role(self::ROLE) === null) {
            throw new RuntimeException('The deanery approver role is not installed.');
        }
        $userId = wp_insert_user([
            'user_login' => $userLogin,
            'user_pass' => wp_generate_password(32, true, true),
            'user_email' => $accountEmail,
            'display_name' => $userLogin,
            'role' => self::ROLE,
        ]);
        if (is_wp_error($userId)) {
            throw new DomainException($userId->get_error_message());
        }
        if (! is_int($userId) || $userId < 1) {
            throw new RuntimeException('The WordPress approver account could not be created.');
        }

        return $this->assignExistingUser($deaneryId, $userId, $settings, $timestamp);
    }

    public function updateAssignment(int $assignmentId, int $deaneryId, ApproverSettings $settings, string $timestamp): void
    {
        $wpUserId = $this->assignmentUser($assignmentId, $deaneryId);
        if ($settings->active && self::user($wpUserId) === null) {
            throw new DomainException('The assigned WordPress user could not be found.');
        }
        $this->update($assignmentId, self::values($settings, $timestamp));
        $this->syncRole($wpUserId);
    }

    public function deactivateAssignment(int $assignmentId, int $deaneryId, string $timestamp): void
    {
        $wpUserId = $this->assignmentUser($assignmentId, $deaneryId);
        $this->update($assignmentId, ['active' => 0, 'updated_at' => $timestamp]);
        $this->syncRole($wpUserId);
    }

    /** @return array<int, array<string, mixed>> */
    private function live(string $columns, string $condition, int|string $value): array
    {
        return $this->fetchRows($this->database->prepare(
            "SELECT {$columns} FROM " . $this->tableName() . ' a INNER JOIN ' . $this->database->prefix()
            . "adct_pi_deaneries d ON d.id = a.deanery_id WHERE {$condition} AND a.active = %d AND d.status = %s ORDER BY a.id ASC",
            $value,
            1,
            'active'
        ));
    }

    private function assignmentUser(int $assignmentId, int $deaneryId): int
    {
        if ($assignmentId < 1 || $deaneryId < 1) {
            throw new InvalidArgumentException('Assignment and deanery IDs must be positive.');
        }
        $assignment = $this->findById($assignmentId);
        if ($assignment === null || (int) ($assignment['deanery_id'] ?? 0) !== $deaneryId) {
            throw new DomainException('The deanery approver assignment could not be found.');
        }

        return (int) ($assignment['wp_user_id'] ?? 0);
    }

    private function syncRole(int $wpUserId): void
    {
        $active = $this->countActiveForUser($wpUserId) > 0;
        $user = self::user($wpUserId);
        if ($user === null && $active) {
            throw new DomainException('The assigned WordPress user could not be found.');
        }
        $active ? $user?->add_role(self::ROLE) : $user?->remove_role(self::ROLE);
    }

    private static function user(int $wpUserId): ?\WP_User
    {
        $user = $wpUserId < 1 ? null : get_user_by('id', $wpUserId);

        return $user instanceof \WP_User ? $user : null;
    }

    /** @return array<string, scalar> */
    private static function values(ApproverSettings $settings, string $timestamp): array
    {
        return [
            'email' => $settings->email,
            'label' => $settings->label,
            'notify_mode' => $settings->notifyMode,
            'reminders_enabled' => $settings->remindersEnabled ? 1 : 0,
            'active' => $settings->active ? 1 : 0,
            'updated_at' => $timestamp,
        ];
    }

    private static function assertIds(int $deaneryId, int $wpUserId = 1): void
    {
        if ($deaneryId < 1 || $wpUserId < 1) {
            throw new InvalidArgumentException('Deanery and WordPress user IDs must be positive.');
        }
    }
}
