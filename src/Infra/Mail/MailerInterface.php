<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail;

interface MailerInterface
{
    /** Queue one validated, single-recipient message; implementations must not bypass the queue for delivery. */
    public function enqueue(OutboundEmail $email): MailQueueEnqueueResult;
}
