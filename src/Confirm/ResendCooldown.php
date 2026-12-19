<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use DateTimeImmutable;
use DomainException;

/** A resend refused because the previous one was inside the cooldown; carries both times for the notice. */
final class ResendCooldown extends DomainException
{
    public function __construct(
        public readonly DateTimeImmutable $lastResentAt,
        public readonly DateTimeImmutable $retryAfter,
        int $candidateId
    ) {
        parent::__construct(sprintf(
            'Candidate %d was already resent at %s; the next confirmation resend may be sent after %s.',
            $candidateId,
            $lastResentAt->format('Y-m-d H:i:s'),
            $retryAfter->format('Y-m-d H:i:s')
        ));
    }
}
