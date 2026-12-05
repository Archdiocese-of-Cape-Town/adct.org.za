<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Integration\Imap;

use ADCT\ParishIntake\Core\Ingestion\Imap\ConnectionFailed;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxEncryption;
use ADCT\ParishIntake\Core\Ingestion\Imap\MessageTooLarge;
use ADCT\ParishIntake\Core\Ingestion\Imap\TlsFailed;
use ADCT\ParishIntake\Core\Ingestion\MailboxSearchCriteria;
use ADCT\ParishIntake\Core\Jobs\MailboxPollingJob;
use ADCT\ParishIntake\Infra\Imap\ImapClients;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('greenmail')]
final class GreenMailMailboxTest extends TestCase
{
    use GreenMailClients;

    #[DataProvider('clients')]
    public function testSmtpDeliveryCanBeSearchedFetchedFiledAndMovedOverImap(string $client): void
    {
        $this->useClient($client);
        $this->deliverMessage();
        $mailbox = $this->openMailbox($this->config());
        $uid = 0;

        try {
            $unseen = $mailbox->search(MailboxSearchCriteria::unseen());
            self::assertNotSame([], $unseen, 'GreenMail did not expose the delivered test message.');
            $uid = end($unseen);
            self::assertIsInt($uid);

            $message = $mailbox->fetch($uid);
            self::assertSame($uid, $message->uid);
            self::assertSame(strlen($message->raw), $message->size);
            self::assertStringContainsString('Subject: GreenMail adapter test', $message->raw);
            self::assertStringContainsString('Example test message.', $message->raw);

            $mailbox->ensureFolder('Processed');
            self::assertContains('Processed', $mailbox->listFolders());

            $mailbox->markSeen($uid);
            self::assertNotContains($uid, $mailbox->search(MailboxSearchCriteria::unseen()));
            $mailbox->move($uid, 'Processed');
            self::assertNotContains($uid, $mailbox->search(MailboxSearchCriteria::all()));
        } finally {
            $mailbox->close();
        }

        $processedMailbox = $this->openMailbox($this->config('Processed'));

        try {
            self::assertContains($uid, $processedMailbox->search(MailboxSearchCriteria::all()));
        } finally {
            $processedMailbox->close();
        }
    }

    #[DataProvider('clients')]
    public function testUnverifiableTlsCertificateIsRefusedByDefault(string $client): void
    {
        $this->useClient($client);
        $this->deliverMessage();

        try {
            $this->openMailbox($this->tlsConfig(verifyPeer: true))->close();
            self::fail('A self-signed certificate must be refused while verification is on.');
        } catch (TlsFailed | ConnectionFailed) {
            // Refused. The legacy stream transport reports some handshake failures as ConnectionFailed.
        }

        // The same server is reachable once verification is explicitly switched off for tests.
        $mailbox = $this->openMailbox($this->tlsConfig(verifyPeer: false));
        $mailbox->close();
        self::assertNotNull($mailbox);
    }

    public function testPlaintextIsRefusedUnlessExplicitlyAllowed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MailboxConnectionConfig(
            host: $this->host(),
            port: $this->port(),
            encryption: MailboxEncryption::NONE,
            username: $this->username(),
            password: $this->password()
        );
    }

    #[DataProvider('clients')]
    public function testOversizedMessageIsRefusedFromItsSizeAndTheConnectionStaysUsable(string $client): void
    {
        $this->useClient($client);
        $this->deliverMessage();
        $mailbox = $this->openMailbox($this->config(maxMessageSizeBytes: MailboxConnectionConfig::DEFAULT_MAX_MESSAGE_SIZE_BYTES));

        try {
            $before = $mailbox->uidNext('INBOX');
        } finally {
            $mailbox->close();
        }

        // 31 MiB of 78-byte lines, over the 30 MiB default.
        $body = str_repeat(str_repeat('a', 76) . "\r\n", intdiv(31 * 1024 * 1024, 78) + 1);
        $this->deliverMessage($this->message('oversized-' . bin2hex(random_bytes(6)) . '@example.test', $body));
        $mailbox = $this->openMailbox($this->config(maxMessageSizeBytes: MailboxConnectionConfig::DEFAULT_MAX_MESSAGE_SIZE_BYTES));

        try {
            $uids = $mailbox->search(MailboxSearchCriteria::afterUid($before - 1));
            self::assertNotSame([], $uids);
            $uid = max($uids);

            try {
                $mailbox->fetch($uid);
                self::fail('A 31 MiB message must be refused under the 30 MiB default.');
            } catch (MessageTooLarge $tooLarge) {
                self::assertGreaterThan(31 * 1024 * 1024, $tooLarge->sizeBytes);
                // Usable means it was refused from RFC822.SIZE, before any body bytes were read.
                self::assertTrue($tooLarge->connectionUsable);
            }

            $mailbox->ensureFolder(MailboxPollingJob::TOO_LARGE_FOLDER);
            $mailbox->move($uid, MailboxPollingJob::TOO_LARGE_FOLDER);
            self::assertNotContains($uid, $mailbox->search(MailboxSearchCriteria::all()));
        } finally {
            $mailbox->close();
        }
    }

    #[DataProvider('clients')]
    public function testUidValidityChangesWhenAFolderIsRecreated(string $client): void
    {
        $this->useClient($client);
        $this->deliverMessage();
        $folder = 'Validity-' . bin2hex(random_bytes(4));
        $mailbox = $this->openMailbox($this->config());

        try {
            $mailbox->ensureFolder($folder);
            $first = $mailbox->uidValidity($folder);
        } finally {
            $mailbox->close();
        }

        sleep(2);
        $this->rawImap($this->host(), $this->port(), $this->username(), $this->password(), [
            'DELETE "' . $folder . '"',
            'CREATE "' . $folder . '"',
        ]);
        $mailbox = $this->openMailbox($this->config());

        try {
            self::assertNotSame($first, $mailbox->uidValidity($folder));
        } finally {
            $mailbox->close();
        }
    }

    public function testBothClientsReadTheSameMoveReceipt(): void
    {
        $receipts = [];

        foreach ([ImapClients::IMAPENGINE, ImapClients::LEGACY] as $client) {
            $this->useClient($client);
            $this->deliverMessage();
            $mailbox = $this->openMailbox($this->config());

            try {
                $mailbox->ensureFolder('Processed');
                $uids = $mailbox->search(MailboxSearchCriteria::all());
                self::assertNotSame([], $uids);
                $receipts[$client] = $mailbox->moveWithReceipt(max($uids), 'Processed');
            } finally {
                $mailbox->close();
            }

            if ($receipts[$client] === null) {
                continue;
            }

            $processed = $this->openMailbox($this->config('Processed'));

            try {
                self::assertSame($receipts[$client]->destinationUidValidity, $processed->uidValidity());
                self::assertContains($receipts[$client]->destinationUid, $processed->search(MailboxSearchCriteria::all()));
            } finally {
                $processed->close();
            }
        }

        self::assertSame(
            $receipts[ImapClients::LEGACY] === null,
            $receipts[ImapClients::IMAPENGINE] === null,
            'Both clients must read COPYUID from the same server reply.'
        );
    }

    private function config(string $folder = 'INBOX', int $maxMessageSizeBytes = MailboxConnectionConfig::DEFAULT_MAX_MESSAGE_SIZE_BYTES): MailboxConnectionConfig
    {
        return new MailboxConnectionConfig(
            host: $this->host(),
            port: $this->port(),
            encryption: MailboxEncryption::NONE,
            username: $this->username(),
            password: $this->password(),
            folders: ['inbox' => $folder, 'processed' => 'Processed'],
            connectTimeout: 5,
            readTimeout: 5,
            maxMessageSizeBytes: $maxMessageSizeBytes,
            allowInsecureForTesting: true
        );
    }

    private function tlsConfig(bool $verifyPeer): MailboxConnectionConfig
    {
        $port = getenv('IMAP_TEST_TLS_PORT');

        return new MailboxConnectionConfig(
            host: $this->host(),
            port: is_string($port) && $port !== '' ? (int) $port : 3993,
            encryption: MailboxEncryption::SSL,
            username: $this->username(),
            password: $this->password(),
            connectTimeout: 5,
            readTimeout: 5,
            verifyPeer: $verifyPeer,
            allowInsecureForTesting: ! $verifyPeer
        );
    }

    private function host(): string
    {
        $host = getenv('IMAP_TEST_HOST');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private function port(): int
    {
        $port = getenv('IMAP_TEST_PORT');

        return is_string($port) && $port !== '' ? (int) $port : 3143;
    }

    private function username(): string
    {
        $username = getenv('IMAP_TEST_USERNAME');

        return is_string($username) && $username !== '' ? $username : 'intake@example.test';
    }

    private function password(): string
    {
        $password = getenv('IMAP_TEST_PASSWORD');

        return is_string($password) && $password !== '' ? $password : 'greenmail-test-password';
    }

    private function message(string $messageId, string $body): string
    {
        return implode("\r\n", [
            'From: notices@example.test',
            'To: intake@example.test',
            'Date: Fri, 25 Sep 2026 04:00:00 +0000',
            'Message-ID: <' . $messageId . '>',
            'Subject: GreenMail adapter test',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            $body,
        ]);
    }

    private function deliverMessage(?string $raw = null): void
    {
        $port = getenv('IMAP_TEST_SMTP_PORT');
        $port = is_string($port) && $port !== '' ? (int) $port : 3025;
        $socket = $this->connectToSmtp($this->host(), $port);

        try {
            $this->expectSmtpCode($socket, '220');
            $this->sendSmtpCommand($socket, 'EHLO example.test', '250');
            $this->sendSmtpCommand($socket, 'MAIL FROM:<notices@example.test>', '250');
            $this->sendSmtpCommand($socket, 'RCPT TO:<intake@example.test>', '250');
            $this->sendSmtpCommand($socket, 'DATA', '354');

            $raw ??= $this->message('greenmail-adapter-test@example.test', "Example test message.\r\n");
            $raw = preg_replace('/(?m)^\./', '..', $raw) ?? $raw;
            $data = rtrim($raw, "\r\n") . "\r\n.\r\n";

            for ($offset = 0; $offset < strlen($data); $offset += $written) {
                $written = fwrite($socket, substr($data, $offset, 1048576));
                self::assertIsInt($written);
                self::assertGreaterThan(0, $written);
            }

            $this->expectSmtpCode($socket, '250');
            $this->sendSmtpCommand($socket, 'QUIT', '221');
        } finally {
            fclose($socket);
        }
    }

    /**
     * @return resource
     */
    private function connectToSmtp(string $host, int $port)
    {
        $deadline = microtime(true) + 30;
        $lastError = '';

        while (microtime(true) < $deadline) {
            $errorNumber = 0;
            $errorMessage = '';
            $socket = @stream_socket_client(
                sprintf('tcp://%s:%d', $host, $port),
                $errorNumber,
                $errorMessage,
                1,
                STREAM_CLIENT_CONNECT
            );

            if (is_resource($socket)) {
                stream_set_timeout($socket, 5);

                return $socket;
            }

            $lastError = $errorMessage;
            usleep(250000);
        }

        self::fail('GreenMail SMTP did not become ready: ' . $lastError);
    }

    /**
     * @param resource $socket
     */
    private function sendSmtpCommand($socket, string $command, string $expectedCode): void
    {
        self::assertSame(strlen($command . "\r\n"), fwrite($socket, $command . "\r\n"));
        $this->expectSmtpCode($socket, $expectedCode);
    }

    /**
     * @param resource $socket
     */
    private function expectSmtpCode($socket, string $expectedCode): void
    {
        do {
            $line = fgets($socket);
            self::assertNotFalse($line, 'GreenMail closed the SMTP connection unexpectedly.');
            self::assertSame($expectedCode, substr($line, 0, 3), 'Unexpected GreenMail SMTP response.');
        } while (isset($line[3]) && $line[3] === '-');
    }
}
