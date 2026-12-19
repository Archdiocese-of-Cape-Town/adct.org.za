<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Approval;

use ADCT\ParishIntake\Core\Approval\ApprovalRouteResolver;
use ADCT\ParishIntake\Core\Approval\Approver;
use ADCT\ParishIntake\Core\Auth\Capabilities;

/**
 * Who is asked to approve a parish's event (ADR 0008): its deanery's live approvers plus every
 * active reviewer, so approval never waits on a dean who is not set up. Read live on every call.
 */
final class ApprovalRecipients
{
    /** Reviewers' reminder opt-out; deanery approvers opt out on their own `deanery_approvers` row. */
    public const REVIEWER_REMINDERS_META_KEY = 'adct_pi_approval_reminders';
    public const REVIEWER_MODE_META_KEY = 'adct_pi_approval_notify_mode';

    public function __construct(private readonly ApprovalRouteResolver $routes)
    {
    }

    /** @return array<string, array{role: string, mode: string, reminders: bool}> keyed by lowercase address */
    public function forParish(?int $parishId): array
    {
        $recipients = [];
        foreach ($parishId !== null && $parishId > 0 ? $this->routes->forParish($parishId)->approvers : [] as $approver) {
            $user = get_userdata($approver->wpUserId);
            if ($user instanceof \WP_User && (int) $user->user_status === 0 && user_can($user, Capabilities::APPROVE_DEANERY)) {
                $recipients[$approver->email] = [
                    'role' => 'dean', 'mode' => $approver->notifyMode, 'reminders' => $approver->remindersEnabled,
                ];
            }
        }
        foreach (get_users(['capability' => Capabilities::REVIEW]) as $user) {
            if (! $user instanceof \WP_User || (int) $user->user_status !== 0 || ! user_can($user, Capabilities::REVIEW)
                || filter_var($user->user_email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $recipients[strtolower($user->user_email)] = [
                'role' => 'reviewer',
                'mode' => get_user_meta((int) $user->ID, self::REVIEWER_MODE_META_KEY, true) === Approver::NOTIFY_DIGEST
                    ? Approver::NOTIFY_DIGEST : Approver::NOTIFY_EACH,
                'reminders' => self::remindersOn(get_user_meta((int) $user->ID, self::REVIEWER_REMINDERS_META_KEY, true)),
            ];
        }
        return $recipients;
    }

    public function roleFor(?int $parishId, string $email): ?string
    {
        return $this->forParish($parishId)[strtolower($email)]['role'] ?? null;
    }

    /**
     * The address a signed-in approver is mailed at for this parish, which links acting for them must be bound
     * to (a dean's notice address can differ from their account email), or null when they are no longer one.
     */
    public function addressFor(?int $parishId, int $userId, string $accountEmail): ?string
    {
        $recipients = $this->forParish($parishId);
        foreach ($parishId !== null && $parishId > 0 ? $this->routes->forParish($parishId)->approvers : [] as $approver) {
            if ($approver->wpUserId === $userId && isset($recipients[$approver->email])) {
                return $approver->email;
            }
        }
        $account = strtolower(trim($accountEmail));

        return isset($recipients[$account]) && $recipients[$account]['role'] === 'reviewer' ? $account : null;
    }

    public static function remindersOn(mixed $meta): bool
    {
        return ! in_array($meta, ['0', 'off', 'false', 'no'], true);
    }
}
