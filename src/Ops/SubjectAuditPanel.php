<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Ops;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use ADCT\ParishIntake\Infra\Audit\AuditQuery;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * The read-only audit trail of one record (#58), mounted on the candidate, event and parish screens: at most 25 rows
 * over the whole 24-month retention window, formatted like the audit log screen. A read failure is said out loud.
 */
final class SubjectAuditPanel
{
    private const PANEL_LIMIT = 25;

    public function __construct(
        private readonly AuditLogRepository $audit,
        private readonly ClockInterface $clock,
        private readonly DateTimeZone $timezone
    ) {
    }

    public function render(string $subjectType, int $subjectId, string $heading = 'Audit trail'): void
    {
        $this->renderMany($subjectType, $subjectId > 0 ? [$subjectId] : [], $heading);
    }

    /**
     * The trail of several rows of one subject type, e.g. every contact of a parish.
     *
     * @param list<int> $subjectIds
     */
    public function renderMany(string $subjectType, array $subjectIds, string $heading = 'Audit trail'): void
    {
        if (! in_array($subjectType, AuditSubjectType::values(), true)) {
            throw new InvalidArgumentException('Unknown audit subject type.');
        }

        $now = AuditLogPage::now($this->clock, AuditLogPage::siteZone($this->timezone));
        $entries = [];
        $failed = false;

        try {
            foreach (array_unique(array_filter(array_map('intval', $subjectIds), static fn (int $id): bool => $id > 0)) as $subjectId) {
                array_push($entries, ...$this->audit->entries(AuditQuery::recent(
                    $now,
                    AuditQuery::MAXIMUM_WINDOW_MONTHS,
                    self::PANEL_LIMIT,
                    0,
                    '',
                    $subjectType,
                    $subjectId
                )));
            }
        } catch (Throwable $failure) {
            // A partial trail must not read as a complete one.
            error_log('[ADCT Parish Intake] A subject audit panel could not be read (' . get_class($failure) . ').');
            $failed = true;
        }
        ?>
        <section class="adct-pi-subject-audit" id="adct-pi-subject-audit">
        <h2><?php echo esc_html($heading); ?></h2>
        <?php if ($failed) : ?>
        <p class="adct-pi-audit-error">The audit trail could not be read. The entries exist but the screen could not load them.</p>
        <?php elseif ($entries === []) : ?>
        <p>No audit entries are recorded for this in the last 24 months.</p>
        <?php else : ?>
        <table class="widefat striped">
        <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">Action</th><th scope="col">Details</th></tr></thead>
        <tbody>
        <?php foreach ($entries as $entry) : ?>
        <tr>
        <td><?php echo esc_html(AuditLogPage::time($entry->createdAt, $this->timezone)); ?></td>
        <td><?php echo esc_html($entry->actor); ?></td>
        <td><?php echo esc_html($entry->actionLabel()); ?></td>
        <td><?php echo esc_html(AuditLogPage::details($entry)); ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        </table>
        <p class="description">Read-only. The complete log, with filters, is on the Audit log screen.</p>
        <?php endif; ?>
        </section>
        <?php
    }
}
