<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

use Closure;
use InvalidArgumentException;

/** The audit actor for a browser action: the signed-in user's email address, or the system actor. */
final class ActorResolver
{
    /** The actor recorded for an action nobody signed in can be credited with. */
    public const SYSTEM_ACTOR = 'system';

    /**
     * @param Closure(): (string|null)|null $reader Reads the signed-in user's address; null uses WordPress.
     */
    public function __construct(private readonly ?Closure $reader = null)
    {
    }

    /** @throws InvalidArgumentException when the user's address is not an email address. */
    public function actor(): string
    {
        $email = $this->reader === null ? $this->currentUserEmail() : ($this->reader)();

        if (! is_string($email) || $email === '') {
            return self::SYSTEM_ACTOR;
        }

        if (preg_match('/\A[^\\s@]+@[^\\s@]+\\.[^\\s@]+\\z/D', $email) !== 1) {
            throw new InvalidArgumentException('The audit actor is not an email address.');
        }

        return $email;
    }

    private function currentUserEmail(): ?string
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

        return is_object($user) && isset($user->user_email) && is_string($user->user_email) ? $user->user_email : null;
    }
}
