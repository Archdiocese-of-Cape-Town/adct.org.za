<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review\Login;

use ADCT\ParishIntake\Core\Auth\Capabilities;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenActionHandlerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use DomainException;

/**
 * The LOGIN purpose: an ADR 0007 magic link signs a deanery approver in to the front-end queue.
 * The account is re-read on the GET and again on the POST, so a link stops working the moment
 * the account is deactivated, demoted or given staff access.
 */
final class LoginHandler implements ActionTokenActionHandlerInterface
{
    /** The roles a link may sign in; ADR 0007 keeps everyone else on password (and 2FA) login. */
    public const PORTAL_ROLES = ['parish_contact', 'deanery_approver'];

    /** Any of these makes a passwordless session an admin session, so the account is refused. */
    private const STAFF_CAPABILITIES = [
        'edit_posts', 'manage_options', Capabilities::REVIEW, Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_DIRECTORY,
    ];

    public function purpose(): ActionTokenPurpose
    {
        return ActionTokenPurpose::LOGIN;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        if (self::portalUser($binding->email, $binding->subjectId) === null) {
            return null;
        }
        return new ActionTokenPreview(
            title: __('Log in to the approval queue', 'adct-parish-intake'),
            summary: __(
                'Press the button below to sign in to the parish intake approval queue. '
                . 'This link can be used once and expires after 30 minutes.',
                'adct-parish-intake'
            ),
            submitLabel: __('Log in', 'adct-parish-intake')
        );
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        $user = self::portalUser($binding->email, $binding->subjectId);
        if ($user === null) {
            throw new DomainException('This login link is no longer valid. The account may have been deactivated.');
        }
        wp_set_auth_cookie($user->ID, true);
        return new ActionTokenOutcome(
            __('You are now signed in. Use the approval queue link in the navigation to review events.', 'adct-parish-intake')
        );
    }

    /**
     * The live account a link may be sent to or used by: active, still at this address (and this ID,
     * when the token names one), a deanery approver, holding only portal roles, no capability granted
     * directly to the account and no staff capability.
     */
    public static function portalUser(string $email, ?int $userId = null): ?\WP_User
    {
        $user = get_user_by('email', $email);
        if (! $user instanceof \WP_User || (int) $user->ID < 1 || ($userId !== null && (int) $user->ID !== $userId)
            || (int) $user->user_status !== 0
            || strtolower(trim((string) $user->user_email)) !== strtolower(trim($email))
            || ! user_can($user, Capabilities::APPROVE_DEANERY)
            || (array) $user->roles === [] || array_diff((array) $user->roles, self::PORTAL_ROLES) !== []
            // Any capability granted to the account itself, rather than through a portal role, is refused too.
            || array_diff(array_keys(array_filter((array) $user->caps)), self::PORTAL_ROLES) !== []) {
            return null;
        }
        foreach (self::STAFF_CAPABILITIES as $capability) {
            if (user_can($user, $capability)) {
                return null;
            }
        }
        return $user;
    }
}
