<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** The append-only log of outreach to a parish (today: approval reminders). */
class FollowUpRepository
{
    public const KIND_APPROVAL_REMINDER = 'approval_reminder';
    public const CHANNEL_EMAIL = 'email';

    public function __construct(
        private readonly DatabaseConnection $database,
        private readonly ClockInterface $clock
    ) {
    }

    /**
     * @param int|null $parishId null when there is no parish to attribute the follow-up to
     * @param string|null $note free text for the operator, never shown to a parish
     * @param string|null $sentAt UTC time the message left the queue; now when null
     */
    public function record(
        ?int $parishId,
        string $kind,
        string $channel,
        ?string $note = null,
        ?string $sentAt = null,
        ?string $outcome = null
    ): bool {
        if ($parishId !== null && $parishId < 1) {
            throw new InvalidArgumentException('A follow-up parish must be a real parish.');
        }
        if ($kind !== self::KIND_APPROVAL_REMINDER) {
            throw new InvalidArgumentException('The follow-up kind is not recognised.');
        }
        if ($channel !== self::CHANNEL_EMAIL) {
            throw new InvalidArgumentException('The follow-up channel is not recognised.');
        }
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new InvalidArgumentException('The database prefix is invalid.');
        }
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // $wpdb would turn a null %d into parish 0, so a missing parish is a literal NULL.
        $arguments = [$kind, $channel, $sentAt ?? $now, $outcome, $note, $now, $now];
        $this->database->clearLastError();
        $inserted = $this->database->query($this->database->prepare(
            "INSERT INTO `{$prefix}adct_pi_follow_ups` (parish_id,kind,channel,sent_at,outcome,note,created_at,updated_at) "
            . 'VALUES (' . ($parishId === null ? 'NULL' : '%d') . ',%s,%s,%s,%s,%s,%s,%s)',
            ...($parishId === null ? $arguments : [$parishId, ...$arguments])
        ));
        if ($inserted === false || $this->database->lastError() !== '') {
            throw new RuntimeException('The follow-up could not be recorded.');
        }

        return true;
    }
}
