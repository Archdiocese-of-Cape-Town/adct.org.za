<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

/** How many mailboxes a run checked, and why it left the others; carried through a redirect as five counts. */
final readonly class MailboxCheckReport
{
    public function __construct(
        public int $checked,
        public int $failed = 0,
        public int $waitingToRetry = 0,
        public int $notReached = 0,
        public int $switchedOff = 0
    ) {
    }

    public static function fromQuery(string $value): ?self
    {
        return preg_match('/\A\d{1,4}(?:-\d{1,4}){4}\z/D', $value) === 1
            ? new self(...array_map('intval', explode('-', $value))) : null;
    }

    public function toQuery(): string
    {
        return implode('-', [$this->checked, $this->failed, $this->waitingToRetry, $this->notReached, $this->switchedOff]);
    }

    /** Every active mailbox was read, and there was at least one. */
    public function isClean(): bool
    {
        return $this->checked > 0 && $this->failed + $this->waitingToRetry + $this->notReached === 0;
    }

    public function sentence(): string
    {
        $parts = [match ($this->checked) {
            0 => 'No mailbox was checked.',
            1 => '1 mailbox was checked.',
            default => $this->checked . ' mailboxes were checked.',
        }];
        foreach ([
            [$this->failed, 'could not be read: see Last error under Sources.'],
            [$this->waitingToRetry, 'not checked: waiting to try again after a failure.'],
            [$this->notReached, 'not checked: the run ended before reaching it.'],
            [$this->switchedOff, 'not checked: the mailbox is switched off, or its source is not Active.'],
        ] as [$count, $reason]) {
            if ($count > 0) {
                $parts[] = $count . ' ' . $reason;
            }
        }
        if ($this->checked + $this->failed + $this->waitingToRetry + $this->notReached + $this->switchedOff === 0) {
            $parts[] = 'No mailbox is set up.';
        }

        return implode(' ', $parts);
    }
}
