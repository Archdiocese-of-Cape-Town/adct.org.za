<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Imap;

use ADCT\ParishIntake\Core\Ports\ProcessedMailRetentionInterface;
use ADCT\ParishIntake\Intake\Imap\AuthenticationFailed;
use ADCT\ParishIntake\Intake\Imap\ConnectionFailed;
use ADCT\ParishIntake\Intake\Imap\ImapClients;
use ADCT\ParishIntake\Intake\Imap\ImapEngineMailbox;
use ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;
use ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria;
use ADCT\ParishIntake\Intake\Imap\MessageTooLarge;
use ADCT\ParishIntake\Intake\Imap\ProtocolError;
use ADCT\ParishIntake\Intake\Imap\Timeout;
use ADCT\ParishIntake\Intake\Imap\TlsFailed;
use ADCT\ParishIntake\Intake\Imap\TransportInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/** Every scripted IMAP conversation runs against both clients (ADR 0027): ImapEngine and legacy. */
final class ImapClientParityTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function clients(): array
    {
        return [
            ImapClients::IMAPENGINE => [ImapClients::IMAPENGINE],
            ImapClients::LEGACY => [ImapClients::LEGACY],
        ];
    }

    #[DataProvider('clients')]
    public function testProcessedCleanupUsesOnlyServerSideUidsAndTargetedExpunge(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS')
            . "* OK [UIDVALIDITY 123] valid\r\nA0003 OK SELECT completed\r\n"
            . "* SEARCH 42 17\r\nA0004 OK SEARCH completed\r\n"
            . "A0005 OK STORE completed\r\nA0006 OK EXPUNGE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        self::assertSame(
            ['validity' => 123, 'uid' => 17],
            $mailbox->nextOldProcessedUid(new DateTimeImmutable('2026-09-01 UTC'), 0)
        );
        $mailbox->deleteOldProcessedUid(17, 123);
        self::assertSame("A0003 SELECT \"Processed\"\r\n", $transport->writes[2]);
        self::assertSame("A0004 UID SEARCH BEFORE 01-Sep-2026\r\n", $transport->writes[3]);
        self::assertSame("A0005 UID STORE 17 +FLAGS.SILENT (\\Deleted)\r\n", $transport->writes[4]);
        self::assertSame("A0006 UID EXPUNGE 17\r\n", $transport->writes[5]);
    }

    #[DataProvider('clients')]
    public function testProcessedCleanupRefusesMailboxWideExpungeWithoutUidplus(string $client): void
    {
        $transport = $this->scripted($client,
            "* OK ready\r\nA0001 OK login\r\n* CAPABILITY IMAP4rev1\r\nA0002 OK capabilities\r\n"
            . "* OK [UIDVALIDITY 123] valid\r\nA0003 OK SELECT completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $this->expectException(ProtocolError::class);
        try {
            $mailbox->deleteOldProcessedUid(17, 123);
        } finally {
            self::assertCount(3, $transport->writes);
        }
    }

    #[DataProvider('clients')]
    public function testProcessedCleanupRefusesAChangedUidValidity(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS')
            . "* OK [UIDVALIDITY 456] valid\r\nA0003 OK SELECT completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $this->expectException(ProtocolError::class);
        try {
            $mailbox->deleteOldProcessedUid(17, 123);
        } finally {
            self::assertCount(3, $transport->writes);
        }
    }

    #[DataProvider('clients')]
    public function testSearchParsesUntaggedResultsAndBuildsSupportedCriteria(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* 2 EXISTS\r\nA0003 OK SELECT completed\r\n"
            . "* SEARCH 7 9\r\nA0004 OK SEARCH completed\r\n"
            . "* SEARCH\r\nA0005 OK SEARCH completed\r\n"
            . "* SEARCH 7 9\r\nA0006 OK SEARCH completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(
            [7, 9],
            $mailbox->search(new MailboxSearchCriteria(
                unseen: true,
                since: new DateTimeImmutable('2026-10-07T18:00:00+02:00')
            ))
        );
        self::assertSame([], $mailbox->search(MailboxSearchCriteria::all()));
        self::assertSame([7, 9], $mailbox->search(MailboxSearchCriteria::unseen()));
        self::assertSame("A0004 UID SEARCH UNSEEN SINCE 07-Oct-2026\r\n", $transport->writes[3]);
        self::assertSame("A0005 UID SEARCH ALL\r\n", $transport->writes[4]);
    }

    #[DataProvider('clients')]
    public function testSearchAfterUidUsesAnExclusiveLowerBoundAndSortsTheResults(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* OK [UIDVALIDITY 55771] UIDs valid\r\n"
            . "A0003 OK SELECT completed\r\n"
            . "* SEARCH 12 9 10\r\nA0004 OK SEARCH completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame([9, 10, 12], $mailbox->search(MailboxSearchCriteria::afterUid(8)));
        self::assertSame("A0004 UID SEARCH UID 9:*\r\n", $transport->writes[3]);
    }

    #[DataProvider('clients')]
    public function testSearchUsesAnUpperUidBoundWhenProvided(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* OK [UIDVALIDITY 55771] UIDs valid\r\n"
            . "A0003 OK SELECT completed\r\n"
            . "* SEARCH 11 12 15\r\nA0004 OK SEARCH completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(
            [11, 12, 15],
            $mailbox->searchFolder(new MailboxSearchCriteria(afterUid: 10, beforeUid: 15), 'Processed')
        );
        self::assertSame("A0004 UID SEARCH UID 11:15\r\n", $transport->writes[3]);
    }

    #[DataProvider('clients')]
    public function testReturnsUidValidityFromTheSelectedInbox(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* OK [UIDVALIDITY 55771] UIDs valid\r\n"
            . "A0003 OK SELECT completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(55771, $mailbox->uidValidity());
        self::assertSame("A0003 SELECT \"INBOX\"\r\n", $transport->writes[2]);
    }

    #[DataProvider('clients')]
    public function testUidValidityRequiresTheServerSelectResponse(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake() . "A0003 OK SELECT completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $this->expectException(ProtocolError::class);
        $mailbox->uidValidity();
    }

    #[DataProvider('clients')]
    public function testListsFoldersAndCreatesAMissingFolder(string $client): void
    {
        $listTransport = $this->scripted($client,
            $this->successfulHandshake()
            . "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n"
            . "* LIST (\\HasNoChildren) \"/\" \"Parish Inbox\"\r\n"
            . "A0003 OK LIST completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $listTransport);

        self::assertSame(['INBOX', 'Parish Inbox'], $mailbox->listFolders());
        self::assertSame("A0003 LIST \"\" \"*\"\r\n", $listTransport->writes[2]);

        $createTransport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK LIST completed\r\n"
            . "A0004 OK CREATE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $createTransport);
        $mailbox->ensureFolder('Processed');

        self::assertSame("A0004 CREATE \"Processed\"\r\n", $createTransport->writes[3]);
    }

    #[DataProvider('clients')]
    public function testEmptyFolderNamesAreRejected(string $client): void
    {
        $mailbox = $this->open($client,
            $this->config(),
            $this->scripted($client, $this->successfulHandshake())
        );

        $this->expectException(InvalidArgumentException::class);
        $mailbox->ensureFolder(' ');
    }

    #[DataProvider('clients')]
    public function testEscapesQuotesAndBackslashesInLoginCredentials(string $client): void
    {
        $transport = $this->scripted($client, $this->successfulHandshake());
        $mailbox = $this->open($client,
            $this->config(username: 'user"\\name', password: 'pa"\\ss'),
            $transport
        );

        self::assertSame('A0001 LOGIN "user\"\\\\name" "pa\"\\\\ss"' . "\r\n", $transport->writes[0]);
        self::assertNotNull($mailbox);
    }

    #[DataProvider('clients')]
    public function testAuthenticationFailureDoesNotExposeThePassword(string $client): void
    {
        $transport = $this->scripted($client,
            "* OK ready\r\nA0001 NO [AUTHENTICATIONFAILED] credentials rejected\r\n"
        );

        try {
            $this->open($client, $this->config(password: 'secret-not-for-logs'), $transport);
            self::fail('Expected invalid mailbox credentials to fail.');
        } catch (AuthenticationFailed $exception) {
            self::assertStringNotContainsString('secret-not-for-logs', $exception->getMessage());
            self::assertTrue($transport->closed);
        }
    }

    public function testMailboxPasswordIsRedactedFromDebugOutput(): void
    {
        $password = 'test-secret-not-for-debug';
        $config = $this->config(password: $password);

        ob_start();
        var_dump($config);
        $debugOutput = (string) ob_get_clean();

        self::assertStringNotContainsString($password, $debugOutput);
        self::assertStringNotContainsString($password, print_r($config, true));
        self::assertStringContainsString('[redacted]', $debugOutput);
    }

    #[DataProvider('clients')]
    public function testBadCommandStatusBecomesPlainLanguageProtocolError(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 BAD unsupported LIST\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        try {
            $mailbox->listFolders();
            self::fail('Expected the unsupported command to fail.');
        } catch (ProtocolError $exception) {
            self::assertStringNotContainsString('unsupported LIST', $exception->getMessage());
            self::assertStringContainsString('mailbox', strtolower($exception->getMessage()));
        }
    }

    #[DataProvider('clients')]
    public function testNoCommandStatusBecomesProtocolError(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 NO [NOPERM] not allowed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $this->expectException(ProtocolError::class);
        $mailbox->listFolders();
    }

    #[DataProvider('clients')]
    public function testFetchReadsACompleteRawLiteralAndMetadata(string $client): void
    {
        $raw = "From: notices@example.test\r\nSubject: Scripted event\r\n\r\nA raw body.\r\n";
        $size = strlen($raw);
        $metadata = sprintf(
            '* 1 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS (\\Seen))',
            $size
        );
        $body = sprintf(
            '* 1 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS (\\Seen) BODY[] {%d}',
            $size,
            $size
        ) . "\r\n" . $raw . ")\r\n";
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . $metadata . "\r\nA0004 OK FETCH metadata completed\r\n"
            . $body . "A0005 OK FETCH body completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $message = $mailbox->fetch(42);

        self::assertSame(42, $message->uid);
        self::assertSame($raw, $message->raw);
        self::assertSame($size, $message->size);
        self::assertSame(['\\Seen'], $message->flags);
        self::assertSame('2026-10-07T09:30:00+02:00', $message->internalDate->format('Y-m-d\TH:i:sP'));
        self::assertSame("A0004 UID FETCH 42 (UID RFC822.SIZE INTERNALDATE FLAGS)\r\n", $transport->writes[3]);
        self::assertSame(
            "A0005 UID FETCH 42 (UID RFC822.SIZE INTERNALDATE FLAGS BODY.PEEK[])\r\n",
            $transport->writes[4]
        );
    }

    #[DataProvider('clients')]
    public function testOversizedMessageIsRejectedBeforeItsBodyIsFetched(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . "* 1 FETCH (UID 43 RFC822.SIZE 21 INTERNALDATE \"07-Oct-2026 09:30:00 +0200\" FLAGS ())\r\n"
            . "A0004 OK FETCH metadata completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(maxMessageSizeBytes: 20), $transport);

        try {
            $mailbox->fetch(43);
            self::fail('Expected the oversized message to be skipped.');
        } catch (MessageTooLarge $exception) {
            self::assertSame(21, $exception->sizeBytes);
            self::assertSame(20, $exception->maxBytes);
            self::assertStringContainsString('limit', strtolower($exception->getMessage()));
            self::assertStringContainsString('20 bytes', $exception->getMessage());
        }

        self::assertStringNotContainsString('BODY.PEEK[]', implode('', $transport->writes));
    }

    #[DataProvider('clients')]
    public function testOversizedLiteralClosesTheDesynchronizedConnection(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . "* 1 FETCH (UID 44 RFC822.SIZE 20 INTERNALDATE \"07-Oct-2026 09:30:00 +0200\" FLAGS ())\r\n"
            . "A0004 OK FETCH metadata completed\r\n"
            . "* 1 FETCH (UID 44 RFC822.SIZE 20 INTERNALDATE \"07-Oct-2026 09:30:00 +0200\" FLAGS () BODY[] {21}\r\n"
            . str_repeat('x', 21)
            . ")\r\nA0005 OK FETCH body completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(maxMessageSizeBytes: 20), $transport);

        try {
            $mailbox->fetch(44);
            self::fail('Expected the oversized literal to be rejected.');
        } catch (MessageTooLarge $exception) {
            self::assertSame(21, $exception->sizeBytes);
            self::assertTrue($transport->closed);
        }
    }

    #[DataProvider('clients')]
    public function testUsesUidMoveWhenServerAdvertisesMove(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "A0003 OK SELECT completed\r\nA0004 OK MOVE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $mailbox->move(77, 'Processed');

        self::assertSame("A0004 UID MOVE 77 \"Processed\"\r\n", $transport->writes[3]);
        self::assertStringNotContainsString('UID COPY', implode('', $transport->writes));
    }

    #[DataProvider('clients')]
    public function testMoveWithReceiptReturnsTheDestinationUidValidityAndUid(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK [COPYUID 99 77 150] MOVE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $receipt = $mailbox->moveWithReceipt(77, 'Processed');

        self::assertNotNull($receipt);
        self::assertSame(99, $receipt->destinationUidValidity);
        self::assertSame(150, $receipt->destinationUid);
    }

    #[DataProvider('clients')]
    public function testMoveWithReceiptDoesNotClaimOwnershipWithoutCopyUid(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "A0003 OK SELECT completed\r\nA0004 OK MOVE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertNull($mailbox->moveWithReceipt(77, 'Processed'));
    }

    #[DataProvider('clients')]
    public function testCopyFallbackReturnsItsExactDestinationUidMapping(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS')
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK [COPYUID 99 77 150] COPY completed\r\n"
            . "A0005 OK STORE completed\r\n"
            . "A0006 OK EXPUNGE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $receipt = $mailbox->moveWithReceipt(77, 'Processed');

        self::assertNotNull($receipt);
        self::assertSame(99, $receipt->destinationUidValidity);
        self::assertSame(150, $receipt->destinationUid);
    }

    #[DataProvider('clients')]
    public function testMoveWithReceiptRejectsACopyUidForAnotherSourceMessage(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK [COPYUID 99 78 150] MOVE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $this->expectException(ProtocolError::class);
        $mailbox->moveWithReceipt(77, 'Processed');
    }

    #[DataProvider('clients')]
    public function testUsesUidExpungeFallbackWhenMoveIsUnavailableButUidplusExists(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS')
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK COPY completed\r\n"
            . "A0005 OK STORE completed\r\n"
            . "A0006 OK EXPUNGE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $mailbox->move(77, 'Processed');

        self::assertSame("A0004 UID COPY 77 \"Processed\"\r\n", $transport->writes[3]);
        self::assertSame("A0005 UID STORE 77 +FLAGS.SILENT (\\Deleted)\r\n", $transport->writes[4]);
        self::assertSame("A0006 UID EXPUNGE 77\r\n", $transport->writes[5]);
    }

    #[DataProvider('clients')]
    public function testUsesMailboxExpungeOnlyWhenUidplusIsUnavailable(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK COPY completed\r\n"
            . "A0005 OK STORE completed\r\n"
            . "A0006 OK EXPUNGE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $mailbox->move(77, 'Processed');

        self::assertSame("A0006 EXPUNGE\r\n", $transport->writes[5]);
    }

    #[DataProvider('clients')]
    public function testDeleteRequiresUidplusToAvoidAnUnsafeMailboxExpungeFallback(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        try {
            $mailbox->delete(77, 'Processed');
            self::fail('Expected the processed-folder deletion to fail closed without UIDPLUS.');
        } catch (ProtocolError $exception) {
            self::assertStringContainsString('UIDPLUS', $exception->getMessage());
        }

        self::assertCount(2, $transport->writes);
        self::assertStringNotContainsString('EXPUNGE', implode('', $transport->writes));
        self::assertStringNotContainsString('UID STORE', implode('', $transport->writes));
    }

    #[DataProvider('clients')]
    public function testUidNextReadsTheFolderHighWatermark(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* STATUS \"Processed\" (UIDNEXT 901)\r\n"
            . "A0003 OK STATUS completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(901, $mailbox->uidNext('Processed'));
        self::assertSame("A0003 STATUS \"Processed\" (UIDNEXT)\r\n", $transport->writes[2]);
    }

    #[DataProvider('clients')]
    public function testMarksMessageSeen(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\nA0004 OK STORE completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);
        $mailbox->markSeen(5);

        self::assertSame("A0004 UID STORE 5 +FLAGS.SILENT (\\Seen)\r\n", $transport->writes[3]);
    }

    #[DataProvider('clients')]
    public function testStartTlsIsRequiredAndPeerVerificationStaysEnabled(string $client): void
    {
        $transport = $this->scripted($client,
            "* OK ready\r\n"
            . "* CAPABILITY IMAP4rev1 STARTTLS\r\nA0001 OK capabilities\r\n"
            . "A0002 OK TLS started\r\n"
            . "A0003 OK login\r\n"
            . "* CAPABILITY IMAP4rev1\r\nA0004 OK capabilities\r\n"
        );
        $mailbox = $this->open($client,
            $this->config(encryption: MailboxEncryption::STARTTLS),
            $transport
        );

        self::assertTrue($transport->tlsEnabled);
        self::assertTrue($transport->config?->verifyPeer);
        self::assertSame("A0002 STARTTLS\r\n", $transport->writes[1]);
        self::assertNotNull($mailbox);
    }

    #[DataProvider('clients')]
    public function testStartTlsFailsWhenTheServerDoesNotAdvertiseIt(string $client): void
    {
        $transport = $this->scripted($client,
            "* OK ready\r\n* CAPABILITY IMAP4rev1\r\nA0001 OK capabilities\r\n"
        );

        try {
            $this->open($client, $this->config(encryption: MailboxEncryption::STARTTLS), $transport);
            self::fail('Expected the mailbox to require STARTTLS.');
        } catch (TlsFailed $exception) {
            self::assertStringContainsString('secure', strtolower($exception->getMessage()));
            self::assertTrue($transport->closed);
        }
    }

    #[DataProvider('clients')]
    public function testConnectionFailureRemainsTypedAndClosesTheTransport(string $client): void
    {
        $transport = $this->scripted($client, '', connectFailure: new ConnectionFailed());

        try {
            $this->open($client, $this->config(), $transport);
            self::fail('Expected the connection attempt to fail.');
        } catch (ConnectionFailed $exception) {
            self::assertStringContainsString('connect', strtolower($exception->getMessage()));
            self::assertTrue($transport->closed);
        }
    }

    #[DataProvider('clients')]
    public function testCloseLogsOutAndClosesTheTransport(string $client): void
    {
        $transport = $this->scripted($client, $this->successfulHandshake() . "A0003 OK logout completed\r\n");
        $mailbox = $this->open($client, $this->config(), $transport);
        $mailbox->close();

        self::assertSame("A0003 LOGOUT\r\n", $transport->writes[2]);
        self::assertTrue($transport->closed);
    }

    public function testUnencryptedConnectionsRequireExplicitTestOptIn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MailboxConnectionConfig(
            host: 'imap.example.test',
            port: 143,
            encryption: MailboxEncryption::NONE,
            username: 'events@example.test',
            password: 'test-secret'
        );
    }

    #[DataProvider('clients')]
    public function testTransportTimeoutRemainsTyped(string $client): void
    {
        $transport = $this->scripted($client, '', new Timeout());

        $this->expectException(Timeout::class);

        $this->open($client, $this->config(), $transport);
    }

    #[DataProvider('clients')]
    public function testMoveReceiptIsReadFromAnUntaggedCopyUidAsDovecotSendsIt(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "A0003 OK SELECT completed\r\n"
            . "* OK [COPYUID 99 77 150] Moved UIDs.\r\n"
            . "* 3 EXPUNGE\r\n"
            . "A0004 OK Move completed.\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $receipt = $mailbox->moveWithReceipt(77, 'Processed');

        self::assertNotNull($receipt);
        self::assertSame(99, $receipt->destinationUidValidity);
        self::assertSame(150, $receipt->destinationUid);
    }

    #[DataProvider('clients')]
    public function testFetchSkipsUnsolicitedFetchResponsesForOtherMessages(string $client): void
    {
        $raw = "Subject: Two\r\n\r\nBody.\r\n";
        $size = strlen($raw);
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . "* 1 FETCH (FLAGS (\\Seen) UID 41)\r\n"
            . sprintf('* 2 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS ())', $size)
            . "\r\nA0004 OK FETCH completed\r\n"
            . sprintf('* 2 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS () BODY[] {%d}', $size, $size)
            . "\r\n" . $raw . ")\r\nA0005 OK FETCH completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        $message = $mailbox->fetch(42);

        self::assertSame($raw, $message->raw);
        self::assertSame([], $message->flags);
    }

    /** @return array<string, array{string, string}> Server text ImapEngine would read as structure. */
    public static function unbalancedReplyText(): array
    {
        $cases = [];

        foreach ([ImapClients::IMAPENGINE, ImapClients::LEGACY] as $client) {
            foreach ([
                'quote' => 'Invalid "credentials',
                'angle bracket' => 'Login failed for <user',
                'closing angle bracket' => 'Login failed for user>',
                'square bracket' => '[ALERT Too many connections',
                'brace' => 'Quota {exceeded} for user',
                'parenthesis' => 'Mailbox (for user is full',
            ] as $name => $text) {
                $cases[$client . ', ' . $name] = [$client, $text];
            }
        }

        return $cases;
    }

    #[DataProvider('unbalancedReplyText')]
    public function testARejectedLoginWithUnbalancedTextIsAnAuthenticationFailure(string $client, string $text): void
    {
        $transport = $this->scripted($client, "* OK ready\r\nA0001 NO " . $text . "\r\n");

        $this->expectException(AuthenticationFailed::class);
        $this->open($client, $this->config(), $transport);
    }

    #[DataProvider('unbalancedReplyText')]
    public function testARefusedCreateWithUnbalancedTextFailsAtOnce(string $client, string $text): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK LIST completed\r\n"
            . "A0004 NO [OVERQUOTA] " . $text . "\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        try {
            $mailbox->ensureFolder('Processed');
            self::fail('Expected the refused CREATE to fail.');
        } catch (ProtocolError $exception) {
            self::assertSame('The requested mailbox folder could not be created.', $exception->getMessage());
        }
    }

    #[DataProvider('unbalancedReplyText')]
    public function testUnbalancedTextAfterAResponseCodeKeepsTheCode(string $client, string $text): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake('UIDPLUS MOVE')
            . "* OK [UIDVALIDITY 123] " . $text . "\r\nA0003 OK SELECT " . $text . "\r\n"
            . "A0004 OK [COPYUID 99 77 150] " . $text . "\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(123, $mailbox->uidValidity());
        self::assertSame(150, $mailbox->moveWithReceipt(77, 'Processed')?->destinationUid);
    }

    #[DataProvider('clients')]
    public function testFetchSkipsAnUnsolicitedFetchWithoutAUid(string $client): void
    {
        $raw = "Subject: One\r\n\r\nBody.\r\n";
        $size = strlen($raw);
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "A0003 OK SELECT completed\r\n"
            . "* 7 FETCH (FLAGS (\\Seen))\r\n"
            . sprintf('* 2 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS ())', $size)
            . "\r\nA0004 OK FETCH completed\r\n"
            . "* 7 FETCH (FLAGS (\\Seen))\r\n"
            . sprintf('* 2 FETCH (UID 42 RFC822.SIZE %d INTERNALDATE "07-Oct-2026 09:30:00 +0200" FLAGS () BODY[] {%d}', $size, $size)
            . "\r\n" . $raw . ")\r\nA0005 OK FETCH completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame($raw, $mailbox->fetch(42)->raw);
    }

    #[DataProvider('clients')]
    public function testListAcceptsANilHierarchyDelimiter(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* LIST (\\HasNoChildren) NIL \"INBOX\"\r\n"
            . "* LIST (\\HasNoChildren) \"/\" \"Too large\"\r\n"
            . "A0003 OK LIST completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(), $transport);

        self::assertSame(['INBOX', 'Too large'], $mailbox->listFolders());
    }

    #[DataProvider('clients')]
    public function testPreauthenticatedGreetingSkipsLogin(string $client): void
    {
        $transport = $this->scripted($client,
            "* PREAUTH ready\r\n* CAPABILITY IMAP4rev1 UIDPLUS\r\nA0001 OK capability completed\r\n"
        );
        $this->open($client, $this->config(), $transport);

        self::assertSame(["A0001 CAPABILITY\r\n"], $transport->writes);
    }

    #[DataProvider('clients')]
    public function testUnexpectedGreetingIsAProtocolErrorAndClosesTheTransport(string $client): void
    {
        $transport = $this->scripted($client, "* BYE too busy\r\n");

        try {
            $this->open($client, $this->config(), $transport);
            self::fail('Expected the greeting to be refused.');
        } catch (ProtocolError) {
            self::assertTrue($transport->closed);
            self::assertSame([], $transport->writes);
        }
    }

    #[DataProvider('clients')]
    public function testCloseAfterAnOversizedLiteralDoesNotWriteToTheClosedConnection(string $client): void
    {
        $transport = $this->scripted($client,
            $this->successfulHandshake()
            . "* LIST () \"/\" {21}\r\n" . str_repeat('x', 21) . "\r\nA0003 OK LIST completed\r\n"
        );
        $mailbox = $this->open($client, $this->config(maxMessageSizeBytes: 20), $transport);

        try {
            $mailbox->listFolders();
            self::fail('Expected the oversized literal to be refused.');
        } catch (MessageTooLarge $exception) {
            self::assertFalse($exception->connectionUsable);
        }

        $mailbox->close();
        self::assertCount(3, $transport->writes);
        self::assertTrue($transport->closed);
    }

    private function scripted(
        string $client,
        string $incoming,
        ?Throwable $readFailure = null,
        ?Throwable $connectFailure = null,
    ): ScriptedTransport {
        return new ScriptedTransport($incoming, $readFailure, $connectFailure, $client === ImapClients::IMAPENGINE);
    }

    private function open(
        string $client,
        MailboxConnectionConfig $config,
        TransportInterface $transport,
    ): MailboxInterface&ProcessedMailRetentionInterface {
        $mailbox = ImapClients::open($config, $client, $transport);

        if ($client === ImapClients::IMAPENGINE) {
            self::assertInstanceOf(ImapEngineMailbox::class, $mailbox);
        }

        return $mailbox;
    }

    private function successfulHandshake(string $capabilities = ''): string
    {
        return "* OK ready\r\n"
            . "A0001 OK login completed\r\n"
            . "* CAPABILITY IMAP4rev1"
            . ($capabilities === '' ? '' : ' ' . $capabilities)
            . "\r\nA0002 OK capability completed\r\n";
    }

    private function config(
        MailboxEncryption $encryption = MailboxEncryption::SSL,
        int $maxMessageSizeBytes = MailboxConnectionConfig::DEFAULT_MAX_MESSAGE_SIZE_BYTES,
        string $username = 'events@example.test',
        string $password = 'test-secret',
    ): MailboxConnectionConfig {
        return new MailboxConnectionConfig(
            host: 'imap.example.test',
            port: $encryption === MailboxEncryption::SSL ? 993 : 143,
            encryption: $encryption,
            username: $username,
            password: $password,
            maxMessageSizeBytes: $maxMessageSizeBytes,
            allowInsecureForTesting: $encryption === MailboxEncryption::NONE
        );
    }
}
