<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenActionHandlerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenStatus;
use ADCT\ParishIntake\WordPress\Database\DatabaseConnectionInterface;
use ADCT\ParishIntake\WordPress\Database\Repository\DeaneryApproverRepository;
use DateTimeZone;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * A deanery approver's per-item or daily-digest choice, from the emailed link (#169). The token grants
 * nothing: preview and save re-resolve the live account and its live assignments, and only the endpoint's
 * nonce-checked transactional POST saves. The choice applies to every assignment live at save time.
 */
final class NotifyModeChangeHandler implements ActionTokenActionHandlerInterface
{
    /** The subject id is the WordPress user id. */
    public const SUBJECT_TYPE = 'approval_preference';

    /** The POST field the form submits, and the preview form field holding the stored mode. */
    public const POST_FIELD = 'adct_notify_mode';
    public const FORM_FIELD = 'notify_mode';

    public const MODES = [
        Approver::NOTIFY_DIGEST => 'One email a day with everything waiting for me',
        Approver::NOTIFY_EACH => 'An email each time something needs me',
    ];

    /** Keyed like MODES; a mode without wording is refused rather than described wrongly. */
    private const SAVED_MESSAGES = [
        Approver::NOTIFY_DIGEST => 'Saved. You will get one email a day listing everything waiting for you. '
            . 'It applies from the next event that needs you.',
        Approver::NOTIFY_EACH => 'Saved. You will get an email each time something needs you. '
            . 'It applies from the next event that needs you.',
    ];

    private const NOT_AN_APPROVER = 'You are no longer an approver, so this preference cannot be changed.';

    public function __construct(
        private readonly DatabaseConnectionInterface $database,
        private readonly DeaneryApproverRepository $approvers,
        private readonly ClockInterface $clock
    ) {
    }

    public function purpose(): ActionTokenPurpose
    {
        return ActionTokenPurpose::CHANGE_NOTIFY_MODE;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        $assignments = $this->liveAssignments($binding);
        if ($assignments === []) {
            return null;
        }

        $details = [sprintf(
            /* translators: %d: the number of deaneries this person approves for. */
            __('This applies to every deanery you approve for (%d in total).', 'adct-parish-intake'),
            count($assignments)
        )];
        if (count(array_unique(array_column($assignments, 'notify_mode'))) > 1) {
            $details[] = __(
                'Your deaneries are currently set differently, so this will make them all the same. '
                . 'An administrator can set them individually on the Deaneries screen.',
                'adct-parish-intake'
            );
        }

        return new ActionTokenPreview(
            __('How often should we email you?', 'adct-parish-intake'),
            __(
                'Choose how often you hear about events waiting for your approval. '
                . 'This changes your own notifications only — it does not approve anything. '
                . 'Your next waiting event uses the new setting.',
                'adct-parish-intake'
            ),
            __('Save my choice', 'adct-parish-intake'),
            $details,
            true,
            [self::FORM_FIELD => self::storedMode($assignments)]
        );
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        throw new LogicException('Changing a notification mode requires a nonce-protected transactional POST.');
    }

    /** The mode is validated before the transaction; account and assignments are re-read inside it. */
    public function save(ActionTokenBinding $binding, string $secret, ActionTokenService $tokens, string $submittedMode): ActionTokenOutcome
    {
        $mode = trim($submittedMode);
        if (! array_key_exists($mode, self::MODES)) {
            throw new DomainException('Please choose either an email for each event or one email a day.');
        }

        $this->exec('START TRANSACTION');
        try {
            $assignments = $this->liveAssignments($binding);
            if ($assignments === []) {
                throw new DomainException(self::NOT_AN_APPROVER);
            }
            if ($tokens->consume($secret, $binding)->status !== ActionTokenStatus::CONSUMED) {
                throw new DomainException('This link has already been used or expired.');
            }

            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $changed = 0;
            foreach ($assignments as $assignment) {
                $this->approvers->update((int) $assignment['id'], ['notify_mode' => $mode, 'updated_at' => $now]);
                $changed += $assignment['notify_mode'] !== $mode ? 1 : 0;
            }

            $prefix = $this->database->prefix();
            if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
                throw new RuntimeException('The notification preference table prefix is invalid.');
            }
            $this->exec($this->database->prepare(
                'INSERT INTO `' . $prefix . 'adct_pi_audit_log`'
                . ' (actor,action,subject_type,subject_id,details,created_at,updated_at) VALUES (%s,%s,%s,%d,%s,%s,%s)',
                $binding->email,
                AuditAction::APPROVER_NOTIFY_MODE_CHANGED->value,
                self::SUBJECT_TYPE,
                $binding->subjectId,
                json_encode([
                    'wp_user_id' => $binding->subjectId,
                    'from' => self::storedMode($assignments),
                    'to' => $mode,
                    'deanery_ids' => array_map(static fn (array $a): int => (int) $a['deanery_id'], $assignments),
                    'changed' => $changed,
                ], JSON_THROW_ON_ERROR),
                $now,
                $now
            ));
            $this->exec('COMMIT');
        } catch (Throwable $failure) {
            $this->exec('ROLLBACK');
            throw $failure;
        }

        if (! array_key_exists($mode, self::SAVED_MESSAGES)) {
            throw new LogicException('A notify mode was saved with no confirmation message.');
        }
        return new ActionTokenOutcome(__(self::SAVED_MESSAGES[$mode], 'adct-parish-intake'));
    }

    /**
     * The bound user's live assignments, or none when the binding is foreign or the account may no longer
     * choose: gone, deactivated, without APPROVE_DEANERY, or its email no longer the one the link was sent to.
     *
     * @return list<array{id: int, deanery_id: int, notify_mode: string}>
     */
    private function liveAssignments(ActionTokenBinding $binding): array
    {
        if ($binding->purpose !== $this->purpose() || $binding->subjectType !== self::SUBJECT_TYPE) {
            return [];
        }
        $user = get_user_by('email', $binding->email);
        if (! $user instanceof \WP_User
            || (int) $user->ID !== $binding->subjectId
            || (int) $user->user_status !== 0
            || strtolower(trim((string) $user->user_email)) !== strtolower(trim($binding->email))
            || ! user_can($user, Capabilities::APPROVE_DEANERY)) {
            return [];
        }
        return $this->approvers->findLiveAssignmentsForUser($binding->subjectId);
    }

    /** @param list<array{notify_mode: string}> $assignments */
    private static function storedMode(array $assignments): string
    {
        $first = $assignments[0]['notify_mode'] ?? Approver::NOTIFY_EACH;
        return array_key_exists($first, self::MODES) ? $first : Approver::NOTIFY_EACH;
    }

    private function exec(string $sql): void
    {
        $this->database->clearLastError();
        if ($this->database->query($sql) === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The notification preference could not be saved.');
        }
    }
}
