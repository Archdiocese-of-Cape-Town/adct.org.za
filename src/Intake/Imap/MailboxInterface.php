<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

/** The IMAP port (ADR 0002): ImapEngineMailbox by default, ImapMailbox until S8. */
interface MailboxInterface
{
    /** @return list<string> */
    public function listFolders(): array;

    public function ensureFolder(string $folder): void;

    public function uidValidity(?string $folder = null): int;

    public function uidNext(string $folder): int;

    /** @return list<int> */
    public function search(MailboxSearchCriteria $criteria): array;

    /** @return list<int> */
    public function searchFolder(MailboxSearchCriteria $criteria, string $folder): array;

    /** @throws MessageTooLarge */
    public function fetch(int $uid): RawMailMessage;

    public function move(int $uid, string $folder): void;

    /** Moves the message; null when the server gives no exact COPYUID mapping. */
    public function moveWithReceipt(int $uid, string $folder): ?MailboxMoveReceipt;

    public function delete(int $uid, string $folder): void;

    public function markSeen(int $uid): void;

    public function close(): void;
}
