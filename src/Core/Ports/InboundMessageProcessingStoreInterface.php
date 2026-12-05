<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ports;

use ADCT\ParishIntake\Core\Ingestion\InboundMessageProcessingRecord;

interface InboundMessageProcessingStoreInterface
{
    public const MAX_REPROCESS_BATCH = 20;

    /** The oldest received message, or an extracting one whose claim started before $staleBefore. */
    public function findNextForProcessing(string $staleBefore): ?InboundMessageProcessingRecord;

    public function findForProcessingById(int $messageId): ?InboundMessageProcessingRecord;

    /**
     * Claims a received message, or an extracting one abandoned before $staleBefore: counts the attempt
     * and records when it started. False when another run holds the claim.
     */
    public function markExtracting(int $messageId, string $timestamp, string $staleBefore): bool;

    /** The optional operator note must contain only safe, text-free parser diagnostics. */
    public function markParsed(int $messageId, string $bodyText, string $timestamp, ?string $operatorNote = null): bool;

    public function markIgnored(int $messageId, string $reason, string $timestamp): bool;

    public function markFailed(int $messageId, string $reason, string $timestamp): bool;

    /**
     * Requeue only failed messages, with their attempt count reset. Their stored raw files, attachments, identity and mailbox checkpoints stay intact.
     *
     * @param list<int> $messageIds
     * @return list<int> IDs that were requeued from failed to received
     */
    public function requeueFailedMessages(array $messageIds, string $timestamp): array;
}
