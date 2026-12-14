<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use DateTimeImmutable;
use InvalidArgumentException;

/** One inbound message's candidates and the sender facts that decide who may be asked to confirm them. */
final readonly class ConfirmationBatch
{
    /**
     * @param list<ConfirmationCandidate> $candidates
     * @param ?ConfirmationReason $emptyReason why there is nothing to send; only with no candidates
     * @param bool $partial only some of the message's drafts (a resend or a reply's preview): no Confirm all link
     */
    public function __construct(
        public int $messageId,
        public int $sourceId,
        public ?string $senderEmail,
        public ?string $senderName,
        public string $subject,
        public DateTimeImmutable $receivedAt,
        public ?string $replyToEmail,
        public string $senderTrust,
        public string $replyToTrust,
        public bool $automatedOrList,
        public ?string $originalMessageId,
        public array $candidates,
        public ?ConfirmationReason $emptyReason = null,
        public bool $partial = false
    ) {
        if ($messageId < 1 || $sourceId < 1) {
            throw new InvalidArgumentException('A confirmation preview needs valid inbound message and source IDs.');
        }
        if (! SenderTrust::isValid($senderTrust) || ! SenderTrust::isValid($replyToTrust)) {
            throw new InvalidArgumentException('A confirmation preview has an invalid sender trust state.');
        }
        if (! array_is_list($candidates) || ($candidates !== [] && $emptyReason !== null)) {
            throw new InvalidArgumentException('Confirmation preview candidates must be a list, and empty with a reason.');
        }
        $ids = [];
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof ConfirmationCandidate || isset($ids[$candidate->id])) {
                throw new InvalidArgumentException('Confirmation preview candidates must have unique valid records.');
            }
            $ids[$candidate->id] = true;
        }
    }
}
