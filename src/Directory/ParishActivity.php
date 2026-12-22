<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * ADR 0030: when each parish and contact was last heard from (`parishes.last_received_at`,
 * `parish_contacts.last_seen_at`). Only ever moves forward, so reprocessing an old message changes nothing.
 * Not audited: it is a reading, not a decision.
 */
class ParishActivity
{
    public function __construct(private readonly DatabaseConnection $database)
    {
    }

    /** An email from this address counts for every parish it is a linked contact of (not a learned or blocked one). */
    public function heardFrom(string $email, DateTimeImmutable $at): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $time = self::utc($at);
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_parishes') . ' p JOIN ' . $this->table('adct_pi_parish_contacts') . ' c ON c.parish_id = p.id'
            . ' SET c.last_seen_at = GREATEST(COALESCE(c.last_seen_at, %s), %s), p.last_received_at = GREATEST(COALESCE(p.last_received_at, %s), %s)'
            . " WHERE c.email = %s AND c.trust IN ('unknown', 'verified')",
            $time, $time, $time, $time, $email
        ));
    }

    /** A My events submission counts for the parish it was made for, and for the signed-in contact's row there. */
    public function heardFromPortal(int $parishId, string $email, DateTimeImmutable $at): void
    {
        if ($parishId < 1) {
            return;
        }
        $time = self::utc($at);
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_parishes') . ' SET last_received_at = GREATEST(COALESCE(last_received_at, %s), %s) WHERE id = %d',
            $time, $time, $parishId
        ));
        $this->execute($this->database->prepare(
            'UPDATE ' . $this->table('adct_pi_parish_contacts') . ' SET last_seen_at = GREATEST(COALESCE(last_seen_at, %s), %s)'
            . ' WHERE parish_id = %d AND email = %s',
            $time, $time, $parishId, strtolower(trim($email))
        ));
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function execute(string $sql): void
    {
        $this->database->clearLastError();
        if ($this->database->query($sql) === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The parish activity could not be recorded.');
        }
    }

    private function table(string $suffix): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new RuntimeException('The database prefix is invalid.');
        }

        return '`' . $prefix . $suffix . '`';
    }
}
