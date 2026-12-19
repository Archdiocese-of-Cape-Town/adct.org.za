<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Infra\Database\AbstractRepository;

final class DeaneryRepository extends AbstractRepository
{
    protected const TABLE_SUFFIX = 'adct_pi_deaneries';

    protected const FIELD_FORMATS = [
        'name' => '%s', 'slug' => '%s', 'dean_name' => '%s', 'vice_dean_name' => '%s',
        'secretary_name' => '%s', 'status' => '%s', 'created_at' => '%s', 'updated_at' => '%s',
    ];

    /** @return array<int, array<string, mixed>> */
    public function findAll(): array
    {
        return $this->fetchRows('SELECT * FROM ' . $this->tableName() . ' ORDER BY name ASC, slug ASC');
    }

    /** @return array<int, array<string, mixed>> each deanery with its active_approver_count */
    public function findAllWithActiveApproverCounts(): array
    {
        return $this->fetchRows('SELECT d.*, (SELECT COUNT(*) FROM ' . $this->database->prefix() . 'adct_pi_deanery_approvers a '
            . 'WHERE a.deanery_id = d.id AND a.active = 1) AS active_approver_count FROM ' . $this->tableName()
            . ' d ORDER BY d.name ASC, d.slug ASC');
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->fetchRow($this->database->prepare('SELECT * FROM ' . $this->tableName() . ' WHERE slug = %s LIMIT 1', $slug));
    }
}
