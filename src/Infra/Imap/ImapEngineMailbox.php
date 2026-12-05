<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Imap;

use ADCT\ParishIntake\Core\Ingestion\Imap\AuthenticationFailed;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxEncryption;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxException;
use ADCT\ParishIntake\Core\Ingestion\Imap\MessageTooLarge;
use ADCT\ParishIntake\Core\Ingestion\Imap\ProtocolError;
use ADCT\ParishIntake\Core\Ingestion\Imap\StreamTransport;
use ADCT\ParishIntake\Core\Ingestion\Imap\TlsFailed;
use ADCT\ParishIntake\Core\Ingestion\Imap\TransportInterface;
use ADCT\ParishIntake\Core\Ingestion\MailboxCheckpoint;
use ADCT\ParishIntake\Core\Ingestion\MailboxMoveReceipt;
use ADCT\ParishIntake\Core\Ingestion\MailboxSearchCriteria;
use ADCT\ParishIntake\Core\Ingestion\RawMailMessage;
use ADCT\ParishIntake\Core\Ports\MailboxInterface;
use ADCT\ParishIntake\Core\Ports\MailboxMoveReceiptProviderInterface;
use ADCT\ParishIntake\Core\Ports\ProcessedMailRetentionInterface;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The mailbox port over directorytree/imapengine (ADR 0027). Same commands, limits and errors
 * as the legacy ImapMailbox; COPYUID is also read from untagged replies.
 */
final class ImapEngineMailbox implements
    MailboxInterface,
    MailboxMoveReceiptProviderInterface,
    ProcessedMailRetentionInterface
{
    private ImapEngineStream $stream;

    private ImapEngineConnection $connection;

    /** @var list<string> */
    private array $capabilities = [];

    private ?string $selectedFolder = null;

    private ?int $selectedUidValidity = null;

    public function __construct(
        private readonly MailboxConnectionConfig $config,
        ?TransportInterface $transport = null,
    ) {
        $this->stream = new ImapEngineStream($transport ?? new StreamTransport(), $config);
        $this->connection = new ImapEngineConnection($this->stream);

        try {
            $this->open();
        } catch (MailboxException $exception) {
            $this->stream->close();
            throw $exception;
        }
    }

    private function open(): void
    {
        $greeting = $this->connection->greet();

        if ($this->config->encryption === MailboxEncryption::STARTTLS) {
            $this->capabilities = $this->readCapabilities();

            if (! $this->supports('STARTTLS') || ! $this->connection->execute('STARTTLS')->ok()) {
                throw new TlsFailed();
            }

            $this->stream->setSocketSetCrypto(true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        }

        if ($greeting !== 'PREAUTH') {
            $login = $this->connection->execute('LOGIN', [
                self::quote($this->config->username),
                self::quote($this->config->password),
            ]);

            if (! $login->ok()) {
                throw new AuthenticationFailed();
            }
        }

        $this->capabilities = $this->readCapabilities();
    }

    public function listFolders(): array
    {
        $reply = $this->require($this->connection->execute('LIST', ['""', '"*"']), 'The mailbox folders could not be listed.');
        $folders = [];

        foreach ($reply->untaggedOfType('LIST') as $response) {
            // * LIST (flags) delimiter name
            if (is_string($response[4] ?? null)) {
                $folders[] = $response[4];
            }
        }

        return array_values(array_unique($folders));
    }

    public function ensureFolder(string $folder): void
    {
        $quotedFolder = $this->quoteFolder($folder);

        if (in_array($folder, $this->listFolders(), true)) {
            return;
        }

        $this->require($this->connection->execute('CREATE', [$quotedFolder]), 'The requested mailbox folder could not be created.');
    }

    public function uidValidity(?string $folder = null): int
    {
        $this->selectFolder($folder ?? $this->inboxFolder());

        if ($this->selectedUidValidity === null) {
            throw new ProtocolError('The mail server did not return the folder UIDVALIDITY value.');
        }

        return $this->selectedUidValidity;
    }

    public function search(MailboxSearchCriteria $criteria): array
    {
        return $this->searchFolder($criteria, $criteria->folder ?? $this->inboxFolder());
    }

    public function searchFolder(MailboxSearchCriteria $criteria, string $folder): array
    {
        $this->selectFolder($folder);
        $keys = [];

        if ($criteria->unseen) {
            $keys[] = 'UNSEEN';
        }

        if ($criteria->since !== null) {
            $keys[] = 'SINCE ' . $criteria->since->format('d-M-Y');
        }

        if ($criteria->before !== null) {
            $keys[] = 'BEFORE ' . $criteria->before->format('d-M-Y');
        }

        if ($criteria->afterUid !== null) {
            if ($criteria->afterUid === MailboxCheckpoint::MAX_UID) {
                return [];
            }

            $keys[] = 'UID ' . ($criteria->afterUid + 1) . ':' . ($criteria->beforeUid ?? '*');
        } elseif ($criteria->beforeUid !== null) {
            $keys[] = 'UID 1:' . $criteria->beforeUid;
        }

        $reply = $this->require(
            $this->connection->execute('UID SEARCH', $keys === [] ? ['ALL'] : $keys),
            'The mailbox messages could not be searched.'
        );
        $uids = array_values(array_unique(
            self::searchUids($reply, 'The mailbox server returned an invalid message identifier.')
        ));
        sort($uids, SORT_NUMERIC);

        return $uids;
    }

    public function fetch(int $uid): RawMailMessage
    {
        $this->validateUid($uid);
        $this->selectFolder($this->inboxFolder());
        $max = $this->config->maxMessageSizeBytes;

        // Read RFC822.SIZE first so an oversized message is refused before its body is requested.
        $metadata = self::fetchedMessage(
            $this->require(
                $this->connection->execute('UID FETCH', [(string) $uid, '(UID RFC822.SIZE INTERNALDATE FLAGS)']),
                'The message details could not be fetched.'
            ),
            $uid,
            false
        );

        if ($metadata['size'] > $max) {
            throw new MessageTooLarge($metadata['size'], $max);
        }

        $message = self::fetchedMessage(
            $this->require(
                $this->connection->execute('UID FETCH', [(string) $uid, '(UID RFC822.SIZE INTERNALDATE FLAGS BODY.PEEK[])']),
                'The raw email could not be fetched.'
            ),
            $uid,
            true
        );

        if ($message['size'] > $max) {
            throw new MessageTooLarge($message['size'], $max);
        }

        $raw = $message['raw'];

        if ($raw === null) {
            throw new ProtocolError('The mail server did not return the raw email body.');
        }

        $actualSize = strlen($raw);

        if ($actualSize > $max) {
            throw new MessageTooLarge($actualSize, $max);
        }

        if ($actualSize !== $message['size']) {
            throw new ProtocolError('The mail server returned an inconsistent email size.');
        }

        return new RawMailMessage(
            uid: $uid,
            raw: $raw,
            size: $actualSize,
            internalDate: $message['internalDate'],
            flags: $message['flags']
        );
    }

    public function move(int $uid, string $folder): void
    {
        $this->moveWithReceipt($uid, $folder);
    }

    public function moveWithReceipt(int $uid, string $folder): ?MailboxMoveReceipt
    {
        $this->validateUid($uid);
        $this->selectFolder($this->inboxFolder());
        $destination = $this->quoteFolder($folder);

        if ($this->supports('MOVE')) {
            $moved = $this->require(
                $this->connection->execute('UID MOVE', [(string) $uid, $destination]),
                'The message could not be moved to the requested folder.'
            );

            return self::copyUidReceipt($moved, $uid);
        }

        $copied = $this->require(
            $this->connection->execute('UID COPY', [(string) $uid, $destination]),
            'The message could not be copied to the requested folder.'
        );
        $receipt = self::copyUidReceipt($copied, $uid);
        $this->require(
            $this->connection->execute('UID STORE', [(string) $uid, '+FLAGS.SILENT', '(\\Deleted)']),
            'The source message could not be marked for removal.'
        );
        $this->require(
            $this->supports('UIDPLUS')
                ? $this->connection->execute('UID EXPUNGE', [(string) $uid])
                : $this->connection->execute('EXPUNGE'),
            'The source message could not be removed after copying.'
        );

        return $receipt;
    }

    public function delete(int $uid, string $folder): void
    {
        $this->validateUid($uid);

        if (! $this->supports('UIDPLUS')) {
            throw new ProtocolError('The mail server must support UIDPLUS to remove messages safely from the processed folder.');
        }

        $this->selectFolder($folder);
        $this->require(
            $this->connection->execute('UID STORE', [(string) $uid, '+FLAGS.SILENT', '(\\Deleted)']),
            'The message could not be marked for deletion.'
        );
        $this->require(
            $this->connection->execute('UID EXPUNGE', [(string) $uid]),
            'The message could not be removed from the folder.'
        );
    }

    public function uidNext(string $folder): int
    {
        $reply = $this->require(
            $this->connection->execute('STATUS', [$this->quoteFolder($folder), '(UIDNEXT)']),
            'The mailbox folder UIDNEXT value could not be read.'
        );

        foreach ($reply->untaggedOfType('STATUS') as $response) {
            $items = $response[3] ?? null;

            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $index => $item) {
                if (is_string($item) && strcasecmp($item, 'UIDNEXT') === 0) {
                    $uidNext = self::positiveInt($items[$index + 1] ?? null);

                    if ($uidNext !== null) {
                        return $uidNext;
                    }
                }
            }
        }

        throw new ProtocolError('The mail server did not return the folder UIDNEXT value.');
    }

    public function markSeen(int $uid): void
    {
        $this->validateUid($uid);
        $this->selectFolder($this->inboxFolder());
        $this->require(
            $this->connection->execute('UID STORE', [(string) $uid, '+FLAGS.SILENT', '(\\Seen)']),
            'The message could not be marked as read.'
        );
    }

    public function nextOldProcessedUid(DateTimeImmutable $before, int $afterUid): array
    {
        if ($afterUid < 0 || $afterUid >= MailboxCheckpoint::MAX_UID) {
            throw new InvalidArgumentException('The Processed folder UID cursor is invalid.');
        }

        $this->selectFolder($this->processedFolder());
        $validity = $this->selectedUidValidity;

        if ($validity === null) {
            throw new ProtocolError('The Processed folder did not return UIDVALIDITY.');
        }

        // BEFORE uses the server's INTERNALDATE, by calendar day. Keep the entire cutoff day.
        $keys = ['BEFORE ' . $before->format('d-M-Y')];

        if ($afterUid > 0) {
            $keys[] = 'UID ' . ($afterUid + 1) . ':*';
        }

        $reply = $this->require($this->connection->execute('UID SEARCH', $keys), 'The Processed folder could not be searched.');
        $uids = array_values(array_filter(
            self::searchUids($reply, 'The mail server returned an invalid Processed message UID.'),
            static fn (int $uid): bool => $uid > $afterUid
        ));

        return ['validity' => $validity, 'uid' => $uids === [] ? null : min($uids)];
    }

    public function deleteOldProcessedUid(int $uid, int $expectedValidity): void
    {
        $this->validateUid($uid);
        $this->selectFolder($this->processedFolder());

        if ($this->selectedUidValidity === null || $this->selectedUidValidity !== $expectedValidity) {
            throw new ProtocolError('The Processed folder UID identity changed; nothing was deleted.');
        }

        if (! $this->supports('UIDPLUS')) {
            throw new ProtocolError('Safe Processed-folder cleanup requires UIDPLUS; no messages were deleted.');
        }

        $this->require(
            $this->connection->execute('UID STORE', [(string) $uid, '+FLAGS.SILENT', '(\\Deleted)']),
            'The old Processed message could not be marked for deletion.'
        );
        $this->require(
            $this->connection->execute('UID EXPUNGE', [(string) $uid]),
            'The old Processed message could not be removed.'
        );
    }

    public function close(): void
    {
        $this->selectedFolder = null;
        $this->selectedUidValidity = null;

        if (! $this->stream->opened()) {
            $this->stream->close();

            return;
        }

        try {
            $this->require($this->connection->execute('LOGOUT'), 'The mail server could not close the mailbox connection.');
        } finally {
            $this->stream->close();
        }
    }

    /** @return list<string> */
    private function readCapabilities(): array
    {
        $reply = $this->require($this->connection->execute('CAPABILITY'), 'Could not read the mail server capabilities.');

        foreach ($reply->untaggedOfType('CAPABILITY') as $response) {
            $names = array_filter(array_slice($response, 2), 'is_string');

            return array_values(array_unique(array_map('strtoupper', $names)));
        }

        return [];
    }

    private function supports(string $capability): bool
    {
        return in_array(strtoupper($capability), $this->capabilities, true);
    }

    private function selectFolder(string $folder): void
    {
        if ($this->selectedFolder === $folder) {
            return;
        }

        $reply = $this->require(
            $this->connection->execute('SELECT', [self::quote($folder)]),
            'The requested mailbox folder could not be opened.'
        );
        $this->selectedUidValidity = null;

        foreach ($reply->untagged as $response) {
            $code = $response[2] ?? null;

            if (is_array($code) && is_string($code[0] ?? null) && strcasecmp($code[0], 'UIDVALIDITY') === 0) {
                $this->selectedUidValidity = self::positiveInt($code[1] ?? null);
                break;
            }
        }

        $this->selectedFolder = $folder;
    }

    private function require(ImapReply $reply, string $message): ImapReply
    {
        if (! $reply->ok()) {
            throw new ProtocolError($message);
        }

        return $reply;
    }

    /** @return list<int> */
    private static function searchUids(ImapReply $reply, string $invalidMessage): array
    {
        $uids = [];

        foreach ($reply->untaggedOfType('SEARCH') as $response) {
            foreach (array_slice($response, 2) as $value) {
                $uid = self::positiveInt($value);

                if ($uid === null) {
                    throw new ProtocolError($invalidMessage);
                }

                $uids[] = $uid;
            }
        }

        return $uids;
    }

    /**
     * Finds the FETCH response for one UID; unsolicited FETCH responses for other messages are skipped.
     *
     * @return array{size: int, internalDate: DateTimeImmutable, flags: list<string>, raw: ?string}
     */
    private static function fetchedMessage(ImapReply $reply, int $requestedUid, bool $expectBody): array
    {
        foreach ($reply->untagged as $response) {
            $items = $response[3] ?? null;

            if (! is_string($response[2] ?? null) || strcasecmp($response[2], 'FETCH') !== 0 || ! is_array($items)) {
                continue;
            }

            $values = [];
            $raw = null;

            for ($index = 0; $index < count($items); $index++) {
                $name = is_string($items[$index]) ? strtoupper($items[$index]) : '';

                // BODY[] arrives as the atom BODY, an empty section list, then the literal.
                if (($name === 'BODY' || $name === 'BODY.PEEK') && ($items[$index + 1] ?? null) === []) {
                    $raw = is_string($items[$index + 2] ?? null) ? $items[$index + 2] : null;
                    $index += 2;
                    continue;
                }

                $values[$name] = $items[$index + 1] ?? null;
                $index++;
            }

            if ($expectBody && $raw === null) {
                continue;
            }

            if (! array_key_exists('UID', $values)) {
                throw new ProtocolError('The mail server did not identify the fetched message.');
            }

            if (self::positiveInt($values['UID']) !== $requestedUid) {
                continue;
            }

            $size = is_string($values['RFC822.SIZE'] ?? null) && ctype_digit($values['RFC822.SIZE'])
                ? (int) $values['RFC822.SIZE']
                : null;

            if ($size === null) {
                throw new ProtocolError(array_key_exists('RFC822.SIZE', $values)
                    ? 'The mail server returned an invalid message size.'
                    : 'The mail server did not return the message size.');
            }

            if (! is_string($values['INTERNALDATE'] ?? null)) {
                throw new ProtocolError('The mail server did not return the message date.');
            }

            $internalDate = DateTimeImmutable::createFromFormat('!d-M-Y H:i:s O', $values['INTERNALDATE']);
            $dateErrors = DateTimeImmutable::getLastErrors();

            if (
                $internalDate === false
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            ) {
                throw new ProtocolError('The mail server returned an invalid message date.');
            }

            if (! is_array($values['FLAGS'] ?? null)) {
                throw new ProtocolError('The mail server did not return the message flags.');
            }

            return [
                'size' => $size,
                'internalDate' => $internalDate,
                'flags' => array_values(array_filter($values['FLAGS'], 'is_string')),
                'raw' => $raw,
            ];
        }

        throw new ProtocolError('The requested message is no longer available in this mailbox.');
    }

    /** Reads [COPYUID validity source destination] from the tagged or an untagged reply (RFC 4315, RFC 6851). */
    private static function copyUidReceipt(ImapReply $reply, int $sourceUid): ?MailboxMoveReceipt
    {
        $code = $reply->responseCodes('COPYUID')[0] ?? null;

        if ($code === null) {
            return null;
        }

        $uidValidity = self::positiveInt($code[1] ?? null);
        $mappedSourceUid = self::singleUidSetValue($code[2] ?? null);
        $destinationUid = self::singleUidSetValue($code[3] ?? null);

        if ($uidValidity === null || $mappedSourceUid !== $sourceUid || $destinationUid === null) {
            throw new ProtocolError('The mail server returned an invalid COPYUID mapping for the moved message.');
        }

        return new MailboxMoveReceipt($uidValidity, $destinationUid);
    }

    /** A uid-set naming exactly one UID: "7" or "7:7". */
    private static function singleUidSetValue(mixed $uidSet): ?int
    {
        if (! is_string($uidSet) || preg_match('/\A([1-9][0-9]*)(?::([1-9][0-9]*))?\z/D', $uidSet, $matches) !== 1) {
            return null;
        }

        $first = self::positiveInt($matches[1]);

        return $first !== null && $first === self::positiveInt($matches[2] ?? $matches[1]) ? $first : null;
    }

    /** A UID-range integer (1..2^32-1) from a server string, or null. */
    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/\A[0-9]+\z/D', $value) !== 1) {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => MailboxCheckpoint::MAX_UID],
        ]);

        return is_int($number) ? $number : null;
    }

    private function processedFolder(): string
    {
        if (! isset($this->config->folders['processed'])) {
            throw new InvalidArgumentException('A Processed folder must be configured for retention.');
        }

        return $this->config->folders['processed'];
    }

    private function inboxFolder(): string
    {
        return $this->config->folders['inbox'];
    }

    private function validateUid(int $uid): void
    {
        if ($uid < 1) {
            throw new InvalidArgumentException('An IMAP message UID must be a positive integer.');
        }
    }

    private function quoteFolder(string $folder): string
    {
        if (trim($folder) === '') {
            throw new InvalidArgumentException('Enter a mailbox folder name.');
        }

        return self::quote($folder);
    }

    private static function quote(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('IMAP quoted strings cannot contain control characters.');
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
