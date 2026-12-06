<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenActionHandlerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;

/** An approver's emailed Edit link: corrects title, date, time and description without deciding anything. */
final class ApprovalEditHandler implements ActionTokenActionHandlerInterface
{
    use ApprovalSql;

    private const EDITABLE = ['title', 'event_date', 'event_time', 'description'];

    public function __construct(
        private readonly DatabaseConnectionInterface $database,
        private readonly ApprovalRecipients $recipients,
        private readonly ClockInterface $clock
    ) {
    }

    public function purpose(): ActionTokenPurpose
    {
        return ActionTokenPurpose::EDIT;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        $row = $this->candidate($binding);
        if ($row === null || ! $this->entitled($row, $binding)) {
            return null;
        }
        $fields = json_decode((string) ($row['fields'] ?? ''), true);
        if (! is_array($fields)) {
            throw new RuntimeException('The editable candidate fields are invalid.');
        }
        $available = $this->editable($row, $fields);
        return new ActionTokenPreview(
            'Correct event preview',
            $available
                ? 'Make corrections, then save. This does not publish or approve the event.'
                : 'This event has already been decided or needs manual review.',
            'Save corrections',
            ['Venue and parish cannot be changed through this link. Contact the intake office if either is wrong.'],
            $available,
            $available ? [
                'title' => (string) ($fields['title'] ?? ''),
                'event_date' => ApprovalPreview::editDate((string) ($fields['event_date'] ?? '')),
                'event_time' => (string) ($fields['event_time'] ?? '09:00'),
                'description' => (string) ($fields['description'] ?? ''),
            ] : []
        );
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        throw new LogicException('An edit requires a nonce-protected transactional POST.');
    }

    /** @param array<string, mixed> $edits */
    public function save(ActionTokenBinding $binding, string $secret, ActionTokenService $tokens, array $edits): ActionTokenOutcome
    {
        [$title, $date, $time, $description] = array_map(
            static fn (string $key): string => trim((string) ($edits[$key] ?? '')),
            self::EDITABLE
        );
        $parsed = DateTimeImmutable::createFromFormat('!d/m/Y', $date, new DateTimeZone('Africa/Johannesburg'));
        if ($title === '' || strlen($title) > 255 || strlen($description) > 2000
            || preg_match('//u', $title) !== 1 || preg_match('//u', $description) !== 1
            || $parsed === false || $parsed->format('d/m/Y') !== $date
            || preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D', $time) !== 1) {
            throw new DomainException('Enter a title, valid day-first date (DD/MM/YYYY), time (HH:MM), and a short description.');
        }
        $this->execute('START TRANSACTION');
        try {
            $row = $this->candidate($binding, true);
            if ($row === null || ! $this->entitled($row, $binding) || ! $this->editable($row, [])) {
                throw new DomainException('This event is already decided or you are no longer an approver.');
            }
            $fields = json_decode((string) ($row['fields'] ?? ''), true);
            if (! is_array($fields) || $this->needsManualReview($row, $fields)) {
                throw new DomainException('Ambiguous matches require manual review.');
            }
            if (($parsed->format('Y-m-d') !== ($fields['event_date'] ?? null) || $time !== ($fields['event_time'] ?? null))
                && (isset($fields['event_end_date']) || isset($fields['event_end_time']))) {
                throw new DomainException('For a time range or multi-day event, please contact the intake office to change its dates.');
            }
            if ($tokens->consume($secret, $binding)->status !== ActionTokenStatus::CONSUMED) {
                throw new DomainException('This correction link has already been used or expired.');
            }
            $before = array_intersect_key($fields, array_flip(self::EDITABLE));
            $after = ['title' => $title, 'event_date' => $parsed->format('Y-m-d'), 'event_time' => $time, 'description' => $description];
            $fields = array_merge($fields, $after);
            $now = $this->utcNow();
            $this->execute($this->database->prepare(
                'UPDATE ' . $this->table('adct_pi_event_candidates')
                . ' SET fields = %s, updated_at = %s WHERE id = %d AND status = %s AND decided_at IS NULL',
                json_encode($fields, JSON_THROW_ON_ERROR), $now, $binding->subjectId, 'awaiting_approval'
            ));
            $this->execute($this->database->prepare(
                'INSERT INTO ' . $this->table('adct_pi_audit_log')
                . ' (actor,action,subject_type,subject_id,details,created_at,updated_at) VALUES (%s,%s,%s,%d,%s,%s,%s)',
                $binding->email, 'approver_edited', 'event_candidate', $binding->subjectId,
                json_encode(['before' => $before, 'after' => array_intersect_key($fields, $after)], JSON_THROW_ON_ERROR),
                $now, $now
            ));
            $this->execute('COMMIT');
        } catch (Throwable $failure) {
            $this->execute('ROLLBACK');
            throw $failure;
        }
        return new ActionTokenOutcome('Corrections saved. The event is still awaiting approval; use the approval link to review it again.');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     */
    private function editable(array $row, array $fields): bool
    {
        return $row['status'] === 'awaiting_approval' && empty($row['decided_at'])
            && $row['match_kind'] === 'new' && ! $this->needsManualReview($row, $fields);
    }
}
