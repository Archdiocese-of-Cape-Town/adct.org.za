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
 * The LOGIN purpose: an ADR 0007 magic link signs a deanery approver in to the front-end queue, or a parish
 * contact in to the My events portal (ADR 0028).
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
        $user = self::portalUser($binding->email, $binding->subjectId);
        if ($user === null) {
            return null;
        }
        $approver = self::isApprover($user);
        return new ActionTokenPreview(
            title: $approver ? __('Log in to the approval queue', 'adct-parish-intake') : __('Log in to My events', 'adct-parish-intake'),
            summary: ($approver
                ? __('Press the button below to sign in to the parish intake approval queue. ', 'adct-parish-intake')
                : __('Press the button below to sign in to My events, where you can manage your parish events. ', 'adct-parish-intake'))
                . __('This link can be used once.', 'adct-parish-intake'),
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
        return new ActionTokenOutcome(self::isApprover($user)
            ? __('You are now signed in. Use the approval queue link in the navigation to review events.', 'adct-parish-intake')
            : __('You are now signed in. Open the My events page to see and change your parish events.', 'adct-parish-intake'));
    }

    /** A deanery approver; otherwise the account is a parish contact. */
    public static function isApprover(\WP_User $user): bool
    {
        return user_can($user, Capabilities::APPROVE_DEANERY);
    }

    /**
     * The live account a link may be sent to or used by: active, still at this address (and this ID,
     * when the token names one), a deanery approver or a parish contact, holding only portal roles, no
     * capability granted directly to the account and no staff capability. Which parishes a contact may
     * act for is checked by the portal on every request, not here.
     */
    public static function portalUser(string $email, ?int $userId = null): ?\WP_User
    {
        $user = get_user_by('email', $email);
        if (! $user instanceof \WP_User || (int) $user->ID < 1 || ($userId !== null && (int) $user->ID !== $userId)
            || (int) $user->user_status !== 0
            || strtolower(trim((string) $user->user_email)) !== strtolower(trim($email))
            || ! self::portalOnly($user)) {
            return null;
        }
        return $user;
    }

    /** Only portal roles, no capability granted to the account itself, and no staff capability (also gates the long cookie). */
    public static function portalOnly(\WP_User $user): bool
    {
        if (! (self::isApprover($user) || in_array('parish_contact', (array) $user->roles, true))
            || (array) $user->roles === [] || array_diff((array) $user->roles, self::PORTAL_ROLES) !== []
            // Any capability granted to the account itself, rather than through a portal role, is refused too.
            || array_diff(array_keys(array_filter((array) $user->caps)), self::PORTAL_ROLES) !== []) {
            return false;
        }
        foreach (self::STAFF_CAPABILITIES as $capability) {
            if (user_can($user, $capability)) {
                return false;
            }
        }

        return true;
    }
}
