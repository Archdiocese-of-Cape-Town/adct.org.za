<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Review\Login\LoginHandler;
use ADCT\ParishIntake\Review\Login\MagicLinkLoginRequestPage;
use DomainException;
use RuntimeException;

/**
 * ADR 0029: a directory manager's "Invite to My events" and "Log out everywhere" for a parish contact. Only a
 * portal-only account (LoginHandler::portalUser) is ever created, linked or signed out: an address that
 * belongs to a staff account is refused, so these buttons can never reach an administrator's sessions.
 */
final class PortalAccounts
{
    public const ROLE = 'parish_contact';
    public const NONE = 'none';
    public const PORTAL = 'portal';
    public const OTHER = 'other';

    public function __construct(
        private readonly ParishContactRepository $contacts,
        private readonly MagicLinkLoginRequestPage $links,
        private readonly ActionTokenService $tokens,
        private readonly ClockInterface $clock
    ) {
    }

    /** What the address has: no account, a portal account, or another WordPress account. */
    public function status(string $email): string
    {
        return match (true) {
            LoginHandler::portalUser($email) !== null => self::PORTAL,
            get_user_by('email', $email) instanceof \WP_User => self::OTHER,
            default => self::NONE,
        };
    }

    /**
     * Creates or links the portal account, ties the address's parish links to it and queues a 72-hour sign-in link.
     *
     * @return array{wp_user_id: int, created: bool}
     * @throws DomainException when the address belongs to another kind of account or the email cannot be queued
     */
    public function invite(string $email, string $displayName): array
    {
        $existing = get_user_by('email', $email);
        if ($existing instanceof \WP_User && LoginHandler::portalUser($email, (int) $existing->ID) === null) {
            throw new DomainException('This address already belongs to a WordPress account that cannot use sign-in links, such as a staff account. Use another address for My events.');
        }
        $user = $existing instanceof \WP_User ? $existing : $this->create($email, $displayName);
        if (! in_array(self::ROLE, (array) $user->roles, true)) {
            $user->add_role(self::ROLE); // A deanery approver who is also a parish contact.
        }
        $this->contacts->linkAccount($email, (int) $user->ID, $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        if (! $this->links->invite($email)) {
            throw new DomainException('The My events account is ready, but the invitation email could not be queued. Try again later.');
        }

        return ['wp_user_id' => (int) $user->ID, 'created' => ! $existing instanceof \WP_User];
    }

    /**
     * Ends every WordPress session of the contact's portal account and kills its unused sign-in links.
     *
     * @return array{wp_user_id: int, revoked_links: int}
     */
    public function signOutEverywhere(string $email): array
    {
        $user = LoginHandler::portalUser($email) ?? throw new DomainException('This contact has no My events account to sign out.');
        \WP_Session_Tokens::get_instance((int) $user->ID)->destroy_all();

        return [
            'wp_user_id' => (int) $user->ID,
            'revoked_links' => $this->tokens->revoke([ActionTokenPurpose::LOGIN], 'user', [(int) $user->ID]),
        ];
    }

    private function create(string $email, string $displayName): \WP_User
    {
        if (get_role(self::ROLE) === null) {
            throw new RuntimeException('The parish contact role is not installed.');
        }
        if (strlen($email) > 100) {
            throw new DomainException('A WordPress account email must be no longer than 100 characters.');
        }
        $base = substr(sanitize_user(strstr($email, '@', true) ?: '', true), 0, 50) ?: 'parish-contact';
        $login = $base;
        for ($suffix = 2; username_exists($login); $suffix++) {
            if ($suffix > 50) {
                throw new DomainException('No free WordPress username could be found for this address.');
            }
            $login = $base . '-' . $suffix;
        }
        // No new-user email: the invitation below is the only message the contact gets.
        $userId = wp_insert_user([
            'user_login' => $login,
            'user_pass' => wp_generate_password(32, true, true),
            'user_email' => $email,
            'display_name' => trim($displayName) !== '' ? $displayName : $login,
            'role' => self::ROLE,
        ]);
        if (is_wp_error($userId)) {
            throw new DomainException($userId->get_error_message());
        }
        $user = is_int($userId) && $userId > 0 ? get_user_by('id', $userId) : null;

        return $user instanceof \WP_User ? $user : throw new RuntimeException('The My events account could not be created.');
    }
}
