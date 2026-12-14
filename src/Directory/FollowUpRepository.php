<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** The append-only log of outreach to a parish: approval reminders, inactivity reminders and manual follow-ups. */
class FollowUpRepository
{
    public const KIND_APPROVAL_REMINDER = 'approval_reminder';
    /** ADR 0030: the parish reminder job's "any events?" email. */
    public const KIND_INACTIVITY_REMINDER = 'inactivity_reminder';
    /** ADR 0030: a call, visit or email a directory manager logged by hand. */
    public const KIND_MANUAL = 'manual';
    public const KINDS = [self::KIND_APPROVAL_REMINDER, self::KIND_INACTIVITY_REMINDER, self::KIND_MANUAL];
    public const CHANNEL_EMAIL = 'email';
    public const CHANNELS = ['email' => 'Email', 'phone' => 'Phone call', 'visit' => 'Visit', 'other' => 'Other'];
    public const OUTCOME_QUEUED = 'queued';
    public const OUTCOME_NO_RECIPIENT = 'no_recipient';
    /** What a manual follow-up achieved; the job writes only `queued` and `no_recipient`. */
    public const OUTCOMES = [
        'reached' => 'Spoke to the parish',
        'left_message' => 'Left a message',
        'no_answer' => 'No answer',
        'events_promised' => 'Events promised',
        'no_events' => 'No events planned',
        'contact_changed' => 'Contact details changed',
        'other' => 'Other',
    ];
    private const LABELS = [
        self::KIND_APPROVAL_REMINDER => 'Approval reminder',
        self::KIND_INACTIVITY_REMINDER => 'Reminder email',
        self::KIND_MANUAL => 'Follow-up',
        self::OUTCOME_QUEUED => 'Queued',
        self::OUTCOME_NO_RECIPIENT => 'Nobody to email',
    ];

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
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('The follow-up kind is not recognised.');
        }
        if (! isset(self::CHANNELS[$channel])) {
            throw new InvalidArgumentException('The follow-up channel is not recognised.');
        }
        if ($kind === self::KIND_MANUAL && ($parishId === null || ! isset(self::OUTCOMES[(string) $outcome]))) {
            throw new InvalidArgumentException('A follow-up needs a parish and one of the listed outcomes.');
        }
        $prefix = $this->prefix();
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

    /**
     * The newest follow-ups of one parish, newest first.
     *
     * @return list<array<string, mixed>> id, kind, channel, sent_at, outcome, note
     */
    public function forParish(int $parishId, int $limit = 50): array
    {
        return $parishId < 1 ? [] : $this->rows($this->database->prepare(
            'SELECT id, kind, channel, sent_at, outcome, note FROM `' . $this->prefix() . 'adct_pi_follow_ups`'
            . ' WHERE parish_id = %d ORDER BY sent_at DESC, id DESC LIMIT %d',
            $parishId,
            max(1, min(200, $limit))
        ));
    }

    /**
     * Per parish: the last inactivity reminder and the newest reminder or manual follow-up, for the overdue report.
     *
     * @return array<int, array{last_reminder_at: ?string, latest: ?array<string, mixed>}>
     */
    public function summaryByParish(): array
    {
        $table = '`' . $this->prefix() . 'adct_pi_follow_ups`';
        $summary = [];
        foreach ($this->rows($this->database->prepare(
            "SELECT parish_id, MAX(sent_at) AS last_reminder_at FROM {$table} WHERE parish_id IS NOT NULL AND kind = %s GROUP BY parish_id",
            self::KIND_INACTIVITY_REMINDER
        )) as $row) {
            $summary[(int) $row['parish_id']] = ['last_reminder_at' => (string) $row['last_reminder_at'], 'latest' => null];
        }
        foreach ($this->rows($this->database->prepare(
            "SELECT f.parish_id, f.kind, f.channel, f.sent_at, f.outcome, f.note FROM {$table} f JOIN"
            . " (SELECT MAX(id) AS id FROM {$table} WHERE parish_id IS NOT NULL AND kind IN (%s, %s) GROUP BY parish_id) l ON l.id = f.id",
            self::KIND_INACTIVITY_REMINDER,
            self::KIND_MANUAL
        )) as $row) {
            $id = (int) $row['parish_id'];
            $summary[$id] = ['last_reminder_at' => $summary[$id]['last_reminder_at'] ?? null, 'latest' => $row];
        }

        return $summary;
    }

    /** A kind or outcome as words for the screens. */
    public static function label(?string $value): string
    {
        return self::LABELS[(string) $value] ?? self::OUTCOMES[(string) $value] ?? self::CHANNELS[(string) $value] ?? (string) $value;
    }

    private function prefix(): string
    {
        $prefix = $this->database->prefix();
        if (preg_match('/\A[A-Za-z0-9_]+\z/D', $prefix) !== 1) {
            throw new InvalidArgumentException('The database prefix is invalid.');
        }

        return $prefix;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->database->clearLastError();
        $rows = $this->database->getResults($sql);
        if ($this->database->lastError() !== '') {
            throw new RuntimeException('The follow-up log could not be read.');
        }

        return array_values($rows);
    }
}
