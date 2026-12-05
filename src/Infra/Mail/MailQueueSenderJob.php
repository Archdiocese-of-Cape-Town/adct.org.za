<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail;

use ADCT\ParishIntake\Infra\Jobs\Job;
use ADCT\ParishIntake\Infra\Jobs\JobRunner;
use ADCT\ParishIntake\Infra\Jobs\JobRunStatus;
use ADCT\ParishIntake\Infra\Jobs\JobStepResult;

final class MailQueueSenderJob extends Job
{
    private const IMMEDIATE_TIME_BUDGET_SECONDS = 5;
    private const IMMEDIATE_ITEM_BUDGET = 1;

    private bool $sentRowsPruned = false;

    public function __construct(private readonly MailQueue $queue)
    {
        parent::__construct('send_mail', 'Send queued email', 600);
    }

    public function beginRun(): void
    {
        $this->sentRowsPruned = false;
    }

    public function processNext(?string $checkpoint): ?JobStepResult
    {
        if (! $this->sentRowsPruned) {
            $this->queue->pruneSent();
            $this->sentRowsPruned = true;
        }

        return $this->queue->dispatchOne()->processedItem() ? JobStepResult::continueAt(null) : null;
    }

    /** A bounded send pass right after a login link or confirmation is queued. */
    public function runNow(JobRunner $runner): void
    {
        $result = $runner->run($this, true, self::IMMEDIATE_TIME_BUDGET_SECONDS, self::IMMEDIATE_ITEM_BUDGET);

        if ($result->status === JobRunStatus::FAILED) {
            error_log('[ADCT Parish Intake] Immediate mail dispatch failed; see Scheduled jobs.');
        }
    }
}
