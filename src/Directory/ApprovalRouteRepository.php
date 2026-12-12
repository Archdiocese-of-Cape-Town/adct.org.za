<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Approval\ApprovalRouteSnapshot;
use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Ports\ApprovalRouteRepositoryInterface;
use ADCT\ParishIntake\Infra\Database\AbstractRepository;
use InvalidArgumentException;

/** A parish's deanery, whether it is active, and every approver assigned to it (ADR 0008). */
final class ApprovalRouteRepository extends AbstractRepository implements ApprovalRouteRepositoryInterface
{
    protected const TABLE_SUFFIX = 'adct_pi_parishes';

    public function findForParish(int $parishId): ?ApprovalRouteSnapshot
    {
        if ($parishId < 1) {
            throw new InvalidArgumentException('A parish ID must be positive.');
        }
        $prefix = $this->database->prefix();
        $rows = $this->fetchRows($this->database->prepare(
            'SELECT p.deanery_id, d.status AS deanery_status, a.id AS approver_id, a.wp_user_id, a.email, a.label, '
            . 'a.notify_mode, a.reminders_enabled, a.active FROM ' . $this->tableName() . ' p '
            . "LEFT JOIN {$prefix}adct_pi_deaneries d ON d.id = p.deanery_id "
            . "LEFT JOIN {$prefix}adct_pi_deanery_approvers a ON a.deanery_id = d.id WHERE p.id = %d ORDER BY a.id ASC",
            $parishId
        ));
        if ($rows === []) {
            return null;
        }
        $approvers = [];
        foreach ($rows as $row) {
            if (($row['approver_id'] ?? null) !== null && $row['approver_id'] !== '') {
                $approvers[] = new Approver(
                    (int) $row['approver_id'],
                    (int) ($row['wp_user_id'] ?? 0),
                    (string) ($row['email'] ?? ''),
                    (string) ($row['label'] ?? ''),
                    (string) ($row['notify_mode'] ?? ''),
                    (int) ($row['reminders_enabled'] ?? 0) === 1,
                    (int) ($row['active'] ?? 0) === 1
                );
            }
        }
        $deaneryId = $rows[0]['deanery_id'] ?? null;

        return new ApprovalRouteSnapshot(
            $deaneryId === null || $deaneryId === '' ? null : (int) $deaneryId,
            ($rows[0]['deanery_status'] ?? null) === 'active',
            $approvers
        );
    }
}
