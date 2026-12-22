<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailQueueEnqueueResult;
use ADCT\ParishIntake\Infra\Mail\MailQueueRecord;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use DateTimeImmutable;
use Throwable;

/** A mail queue in memory: what was enqueued, and the rows a repository would read back. */
final class QueueingMailer implements MailerInterface
{
    /** @var list<OutboundEmail> */
    public array $emails = [];

    /** @var list<MailQueueRecord> rows as stored; a test may seed or alter them */
    public array $rows = [];

    public ?Throwable $failWith = null;

    /** Store nothing, as if a concurrent worker's row were lost. */
    public bool $store = true;

    public function __construct(public MailQueueStatus $status = MailQueueStatus::QUEUED)
    {
    }

    public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
    {
        $this->emails[] = $email;
        $id = 16 + count($this->emails);
        if ($this->store) {
            $now = new DateTimeImmutable('2026-10-12 09:15:00');
            $this->rows[] = new MailQueueRecord($id, $email, $this->status, 0, $now, $now);
        }
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return new MailQueueEnqueueResult($id, $this->status, false);
    }

    /** @return list<MailQueueRecord> */
    public function byGroupKey(string $groupKey): array
    {
        return array_values(array_filter($this->rows, static fn (MailQueueRecord $row): bool => $row->email->groupKey === $groupKey));
    }

    public function byRecipientAndGroupKey(string $recipient, string $groupKey): ?MailQueueRecord
    {
        foreach ($this->byGroupKey($groupKey) as $row) {
            if ($row->email->recipient === $recipient) {
                return $row;
            }
        }

        return null;
    }
}
