<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\DeaneryCsvImporter;
use ADCT\ParishIntake\Core\Directory\ImportPlan;
use ADCT\ParishIntake\Core\Directory\ImportRow;
use ADCT\ParishIntake\Core\Directory\ParishCsvImporter;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Intake\SourceRepository;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** CSV import of deaneries and parishes: rows match by slug, update or create, and nothing is ever deleted. */
final class DirectoryImport
{
    private const PARISH_COLUMNS = [
        'name', 'slug', 'area', 'church', 'kind', 'deanery_id', 'address', 'suburb', 'latitude', 'longitude', 'website', 'phone',
        'expected_cadence_days', 'reminders_enabled', 'status', 'notes',
    ];
    private const DEANERY_COLUMNS = ['slug', 'name', 'dean_name', 'vice_dean_name', 'secretary_name'];

    public function __construct(
        private ParishRepository $parishes,
        private DeaneryRepository $deaneries,
        private ContactService $contacts,
        private SourceRepository $sources,
        private Venues $venues,
        private ClockInterface $clock
    ) {
    }

    public function previewParishes(string $csv): ImportPlan
    {
        return (new ParishCsvImporter())->preview($csv, $this->deaneries->findAll(), $this->parishes->findAllForImport());
    }

    public function previewDeaneries(string $csv): ImportPlan
    {
        return (new DeaneryCsvImporter())->preview($csv, $this->deaneries->findAll());
    }

    /**
     * Upserts the parishes, then links parents (a parent may be later in the file), registers each office email
     * as a verified contact and official source, and seeds missing venues.
     */
    public function importParishes(string $csv): ImportPlan
    {
        $deaneryIds = self::idsBySlug($this->deaneries->findAll());
        $current = [];
        foreach ($this->parishes->findAllForImport() as $parish) {
            $current[strtolower((string) ($parish['slug'] ?? ''))] = $parish;
        }
        $plan = self::importable($this->previewParishes($csv));
        $now = $this->now();
        foreach ($plan->rows as $row) {
            $slug = (string) $row->values['slug'];
            if ($row->action !== ImportRow::CREATE && $row->action !== ImportRow::UPDATE) {
                continue;
            }
            $values = self::pick($row->values, self::PARISH_COLUMNS);
            $values['deanery_id'] = $deaneryIds[$row->values['deanery_slug'] ?? ''] ?? null;
            if ($row->action === ImportRow::CREATE) {
                $id = $this->parishes->insert($values + ['parent_parish_id' => null, 'created_at' => $now, 'updated_at' => $now]);
                $current[$slug] = ['id' => $id, 'slug' => $slug, 'parent_parish_id' => null];
            } else {
                $id = (int) ($current[$slug]['id'] ?? 0) ?: throw new RuntimeException('An existing parish could not be found during import.');
                $this->parishes->update($id, $values + ['updated_at' => $now]);
            }
        }
        foreach ($plan->rows as $row) {
            $slug = (string) $row->values['slug'];
            $id = (int) ($current[$slug]['id'] ?? 0);
            $parentSlug = $row->values['parent_slug'];
            $parentId = $parentSlug === null ? null : (int) ($current[$parentSlug]['id'] ?? 0);
            if ($id < 1 || $parentId === 0) {
                throw new RuntimeException('A parish or its parent could not be resolved during import.');
            }
            $currentParent = $current[$slug]['parent_parish_id'] ?? null;
            if (($currentParent === null ? null : (int) $currentParent) !== $parentId) {
                $this->parishes->update($id, ['parent_parish_id' => $parentId, 'updated_at' => $now]);
                $current[$slug]['parent_parish_id'] = $parentId;
            }
            if ($row->values['office_email'] !== null) {
                $this->contacts->linkOfficial($id, (string) $row->values['office_email']);
                $this->sources->registerOfficialEmailIfMissing($id, (string) $row->values['office_email']);
            }
        }
        $this->ensureVenues();

        return $plan;
    }

    public function importDeaneries(string $csv): ImportPlan
    {
        $ids = self::idsBySlug($this->deaneries->findAll());
        $plan = self::importable($this->previewDeaneries($csv));
        $now = $this->now();
        foreach ($plan->rows as $row) {
            $values = self::pick($row->values, self::DEANERY_COLUMNS) + ['updated_at' => $now];
            if ($row->action === ImportRow::CREATE) {
                $this->deaneries->insert($values + ['status' => 'active', 'created_at' => $now]);
            } elseif ($row->action === ImportRow::UPDATE) {
                $this->deaneries->update(($ids[$row->values['slug']] ?? 0) ?: throw new RuntimeException('An existing deanery could not be found during import.'), $values);
            }
        }

        return $plan;
    }

    /** Seeds missing default and outstation venues; returns how many venues were created or repaired. */
    public function ensureVenues(): int
    {
        return $this->venues->importFromParishes($this->parishes->findAllForImport());
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private static function pick(array $values, array $columns): array
    {
        $picked = [];
        foreach ($columns as $column) {
            $picked[$column] = $values[$column] ?? null;
        }

        return $picked;
    }

    private static function importable(ImportPlan $plan): ImportPlan
    {
        return $plan->canImport() ? $plan : throw new InvalidArgumentException('The CSV contains validation errors and cannot be imported.');
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, int>
     */
    private static function idsBySlug(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[strtolower((string) ($row['slug'] ?? ''))] = (int) ($row['id'] ?? 0);
        }
        unset($ids['']);

        return $ids;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
