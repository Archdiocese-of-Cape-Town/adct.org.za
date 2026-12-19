<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\EmailAddress;
use ADCT\ParishIntake\Core\Directory\SenderLookup;
use ADCT\ParishIntake\Core\Directory\SenderLookupResult;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Directory\SenderTrustStateMachine;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use ADCT\ParishIntake\Infra\Audit\AuditAction;
use ADCT\ParishIntake\Infra\Audit\AuditSubjectType;
use ADCT\ParishIntake\Infra\Audit\AuditLogRepository;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Sender links and trust. Trust belongs to the address: every parish link of one address always carries the same
 * trust, and it only moves along SenderTrustStateMachine. Verification never skips approval (ADR 0008).
 */
final class ContactService
{
    private SenderTrustStateMachine $trust;

    public function __construct(
        private ParishContactRepository $contacts,
        private ClockInterface $clock,
        private ?AuditLogRepository $audit = null,
        private ?ActorResolver $actor = null
    ) {
        $this->trust = new SenderTrustStateMachine();
    }

    public function lookup(string $email): SenderLookupResult
    {
        $email = EmailAddress::normalize($email);

        return SenderLookup::fromRows($email, $this->contacts->findByEmail($email));
    }

    public function isBlocked(string $email): bool
    {
        return $this->lookup($email)->trust === SenderTrust::BLOCKED;
    }

    /** Records an unknown From address as an unlinked pending sender; the suggestion is never a link. */
    public function learnPending(string $email, ?int $suggestedParishId = null, ?string $source = null): SenderLookupResult
    {
        $email = EmailAddress::normalize($email);
        if ($suggestedParishId !== null && $suggestedParishId < 1) {
            throw new InvalidArgumentException('A suggested parish ID must be positive.');
        }
        if (! in_array($source, [null, 'signature', 'parser', 'body', 'domain'], true)) {
            throw new InvalidArgumentException('The parish suggestion source is invalid.');
        }
        if (($source === null) !== ($suggestedParishId === null)) {
            throw new InvalidArgumentException('A suggestion requires both a parish and a source.');
        }
        $rows = $this->contacts->findByEmail($email);
        if ($rows === []) {
            $this->contacts->savePendingSender($email, $suggestedParishId, $source, $this->now());
        } elseif (self::trustOf($rows) === SenderTrust::UNKNOWN && self::linkTo($rows, 0) !== null) {
            $this->markPending($email);
        }

        return $this->lookup($email);
    }

    /** An operator's confirmation of a pending sender: links it to the chosen parish and verifies it. */
    public function confirmPending(int $parishId, string $email): SenderLookupResult
    {
        if ($parishId < 1) {
            throw new InvalidArgumentException('Choose a parish to confirm the sender.');
        }
        $email = EmailAddress::normalize($email);
        $rows = $this->requireLinks($email);
        $trust = self::trustOf($rows);
        if ($trust === SenderTrust::VERIFIED && self::linkTo($rows, $parishId) !== null) {
            return $this->lookup($email);
        }
        if ($trust !== SenderTrust::PENDING) {
            throw new DomainException('Only pending senders can be confirmed here.');
        }
        $placeholder = self::linkTo($rows, 0);
        // A learned address never opted into reminders, so confirming it does not opt it in either.
        $this->link($parishId, $email, '', '', false);
        if ($placeholder !== null && $this->contacts->deleteLink((int) $placeholder['id'], 0) !== 1) {
            throw new RuntimeException('The unlinked sender record could not be reconciled.');
        }

        return $this->verify($email);
    }

    /** Adds or updates a parish link; a new address starts unknown, a known one keeps its trust. Reminders are opt-in (ADR 0030). */
    public function link(
        int $parishId,
        string $email,
        string $displayName = '',
        string $roleLabel = '',
        bool $receivesReminders = false
    ): SenderLookupResult {
        return $this->saveLink($parishId, $email, $displayName, $roleLabel, $receivesReminders, SenderTrust::UNKNOWN, true);
    }

    /** Links an unknown address as pending; an address that is (or becomes) known is left as it is. */
    public function linkPending(
        int $parishId,
        string $email,
        string $displayName = '',
        string $roleLabel = '',
        bool $receivesReminders = false
    ): SenderLookupResult {
        $email = EmailAddress::normalize($email);
        // Read twice: a writer that lands between the first read and this one must win.
        for ($read = 0; $read < 2; ++$read) {
            $lookup = SenderLookup::fromRows($email, $this->contacts->findByEmail($email));
            if ($lookup->trust !== SenderTrust::UNKNOWN || $lookup->parishIds !== []) {
                return $lookup;
            }
        }
        if ($parishId < 1) {
            throw new InvalidArgumentException('A parish must be selected for this contact.');
        }
        $this->contacts->savePendingLink(
            $parishId,
            $email,
            self::label($displayName),
            self::label($roleLabel),
            $receivesReminders,
            $this->now()
        );

        return $this->lookup($email);
    }

    /** A parish office address from the directory: verified when new, never changes an existing link. */
    public function linkOfficial(int $parishId, string $email): SenderLookupResult
    {
        return $this->saveLink($parishId, $email, '', '', true, SenderTrust::VERIFIED, false);
    }

    public function updateLink(
        int $contactId,
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders
    ): SenderLookupResult {
        $link = $this->requireLink($contactId, $parishId);
        $email = EmailAddress::normalize($email);
        $previous = EmailAddress::normalize((string) ($link['email'] ?? ''));
        [$displayName, $roleLabel, $now] = [self::label($displayName), self::label($roleLabel), $this->now()];
        if ($previous !== $email) {
            $previousRows = $this->requireLinks($previous);
            if (count($previousRows) === 1 && self::trustOf($previousRows) === SenderTrust::BLOCKED) {
                throw new DomainException('Unblock the address before changing its last parish link.');
            }
        }
        $rows = $this->contacts->findByEmail($email);
        $trust = $rows === [] ? SenderTrust::UNKNOWN : self::trustOf($rows);
        $verifiedAt = self::verifiedAt($rows, $trust, $now);
        if (self::linkTo($rows, $parishId, $contactId) !== null) {
            // The new address already has a link to this parish: keep that one and drop this one.
            $this->contacts->saveLink($parishId, $email, $displayName, $roleLabel, $receivesReminders, $trust, $verifiedAt, $now);
            if ($this->contacts->deleteLink($contactId, $parishId) < 1) {
                throw new RuntimeException('The previous parish contact link could not be removed.');
            }
        } elseif ($this->contacts->updateLink($contactId, $parishId, $email, $displayName, $roleLabel, $receivesReminders, $trust, $verifiedAt, $now) < 1
            && $this->contacts->findLink($contactId, $parishId) === null) {
            throw new RuntimeException('The parish contact link could not be updated.');
        }
        $this->syncTrust($email, $trust, $verifiedAt, $now);

        return $this->lookup($email);
    }

    public function removeLink(int $contactId, int $parishId): void
    {
        $email = EmailAddress::normalize((string) ($this->requireLink($contactId, $parishId)['email'] ?? ''));
        $rows = $this->requireLinks($email);
        if (count($rows) === 1 && self::trustOf($rows) === SenderTrust::BLOCKED) {
            throw new DomainException('Unblock the address before removing its last parish link.');
        }
        if ($this->contacts->deleteLink($contactId, $parishId) < 1) {
            throw new RuntimeException('The parish contact link could not be removed.');
        }
    }

    public function markPending(string $email): SenderLookupResult
    {
        return $this->changeTrust($email, SenderTrust::PENDING);
    }

    /** Verifies the address on every link; an unknown address passes through pending, never skipping a state. */
    public function verify(string $email): SenderLookupResult
    {
        $email = EmailAddress::normalize($email);
        $rows = $this->requireLinks($email);
        $current = self::trustOf($rows);
        if ($current === SenderTrust::UNKNOWN) {
            $this->trust->transition(SenderTrust::UNKNOWN, SenderTrust::PENDING);
            $current = SenderTrust::PENDING;
        }
        $this->trust->transition($current, SenderTrust::VERIFIED);
        $now = $this->now();
        $this->syncTrust($email, SenderTrust::VERIFIED, $current === SenderTrust::VERIFIED ? self::verifiedAt($rows, $current, $now) : $now, $now);

        return $this->lookup($email);
    }

    public function block(string $email): SenderLookupResult
    {
        return $this->changeTrust($email, SenderTrust::BLOCKED);
    }

    /** Only an explicit operator unblock returns a blocked address to unknown. */
    public function unblock(string $email): SenderLookupResult
    {
        $email = EmailAddress::normalize($email);
        $next = $this->trust->transition(self::trustOf($this->requireLinks($email)), SenderTrust::UNKNOWN, true);
        $this->syncTrust($email, $next, null, $this->now());

        return $this->lookup($email);
    }

    /**
     * Audits a contact change against the link it touched: the given row, else this address's link to the parish,
     * else its first row (0 when the address has none). A failed write is logged; the change itself has happened.
     *
     * @param array<string, scalar|null> $details extra facts for the audit row
     */
    public function record(AuditAction $action, string $email, ?int $parishId = null, ?int $contactId = null, array $details = []): void
    {
        if ($this->audit === null || $this->actor === null) {
            return;
        }
        $email = EmailAddress::normalize($email);
        $rows = $this->contacts->findByEmail($email);
        $contactId ??= (int) ((self::linkTo($rows, $parishId ?? -1) ?? $rows[0] ?? [])['id'] ?? 0);
        try {
            $this->audit->write($this->actor->actor(), $action, AuditSubjectType::PARISH_CONTACT, $contactId, [
                'email' => $email,
                'parish_id' => $parishId,
                'trust' => SenderLookup::fromRows($email, $rows)->trust,
            ] + $details);
        } catch (RuntimeException $failure) {
            error_log('[ADCT Parish Intake] The contact audit row could not be written (' . $failure->getMessage() . ').');
        }
    }

    private function saveLink(
        int $parishId,
        string $email,
        string $displayName,
        string $roleLabel,
        bool $receivesReminders,
        string $initialTrust,
        bool $updateExisting
    ): SenderLookupResult {
        $email = EmailAddress::normalize($email);
        $rows = $this->contacts->findByEmail($email);
        if ($parishId < 1) {
            throw new InvalidArgumentException('A parish must be selected for this contact.');
        }
        [$displayName, $roleLabel, $now] = [self::label($displayName), self::label($roleLabel), $this->now()];
        $trust = $rows === [] ? $initialTrust : self::trustOf($rows);
        $verifiedAt = self::verifiedAt($rows, $trust, $now);
        if ($updateExisting || self::linkTo($rows, $parishId) === null) {
            $this->contacts->saveLink($parishId, $email, $displayName, $roleLabel, $receivesReminders, $trust, $verifiedAt, $now);
        }
        $this->syncTrust($email, $trust, $verifiedAt, $now);

        return $this->lookup($email);
    }

    private function changeTrust(string $email, string $next): SenderLookupResult
    {
        $email = EmailAddress::normalize($email);
        $rows = $this->requireLinks($email);
        $next = $this->trust->transition(self::trustOf($rows), $next);
        $now = $this->now();
        $this->syncTrust($email, $next, $next === SenderTrust::VERIFIED ? self::verifiedAt($rows, $next, $now) : null, $now);

        return $this->lookup($email);
    }

    /** Writes the trust to every link of the address and checks they now agree. */
    private function syncTrust(string $email, string $trust, ?string $verifiedAt, string $now): void
    {
        $this->contacts->setTrustForEmail($email, $trust, $verifiedAt, $now);
        if (self::trustOf($this->requireLinks($email)) !== $trust) {
            throw new LogicException('The sender trust state could not be synchronized across parish links.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function requireLinks(string $email): array
    {
        return $this->contacts->findByEmail($email) ?: throw new DomainException('The sender address has no parish links.');
    }

    /** @return array<string, mixed> */
    private function requireLink(int $contactId, int $parishId): array
    {
        if ($contactId < 1 || $parishId < 1) {
            throw new InvalidArgumentException('A parish and contact ID are required.');
        }

        return $this->contacts->findLink($contactId, $parishId) ?? throw new DomainException('The parish contact link could not be found.');
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private static function linkTo(array $rows, int $parishId, ?int $exceptContactId = null): ?array
    {
        foreach ($rows as $row) {
            if ((int) ($row['parish_id'] ?? 0) === $parishId && (int) ($row['id'] ?? 0) !== $exceptContactId) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function trustOf(array $rows): string
    {
        return SenderLookup::fromRows('', $rows)->trust;
    }

    /**
     * The latest verification time already on the address, or $fallback when it has none.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function verifiedAt(array $rows, string $trust, string $fallback): ?string
    {
        if ($trust !== SenderTrust::VERIFIED) {
            return null;
        }
        $times = array_filter(array_column($rows, 'verified_at'), static fn (mixed $time): bool => is_string($time) && $time !== '');

        return $times === [] ? $fallback : max($times);
    }

    private static function label(string $label): string
    {
        $label = trim($label);
        $length = preg_match_all('/[\s\S]/u', $label);
        if ($length === false) {
            throw new InvalidArgumentException('Contact names and role labels must be valid UTF-8 text.');
        }
        if ($length > 191) {
            throw new InvalidArgumentException('Contact names and role labels must be 191 characters or fewer.');
        }

        return $label;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
