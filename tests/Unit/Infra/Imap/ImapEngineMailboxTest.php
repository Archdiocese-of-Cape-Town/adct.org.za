<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Imap;

use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxEncryption;
use ADCT\ParishIntake\Core\Ingestion\Imap\ProtocolError;
use ADCT\ParishIntake\Infra\Imap\ImapClients;
use ADCT\ParishIntake\Infra\Imap\ImapEngine;
use ADCT\ParishIntake\Infra\Imap\ImapEngineMailbox;
use ADCT\ParishIntake\Infra\Imap\ImapReply;
use ADCT\ParishIntake\Tests\Unit\Core\Ingestion\Imap\ScriptedTransport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** ImapEngine-only mapping; shared behaviour is in ImapClientParityTest. */
final class ImapEngineMailboxTest extends TestCase
{
    private const HANDSHAKE = "* OK ready\r\nA0001 OK login\r\n* CAPABILITY IMAP4rev1 UIDPLUS MOVE\r\nA0002 OK caps\r\n";

    public function testUnparseableServerDataBecomesAProtocolError(): void
    {
        $transport = $this->scripted(self::HANDSHAKE . "* LIST () \"/\" \x01\r\nA0003 OK LIST completed\r\n");
        $mailbox = new ImapEngineMailbox($this->config(), $transport);

        try {
            $mailbox->listFolders();
            self::fail('Expected the unparseable response to fail.');
        } catch (ProtocolError $exception) {
            self::assertSame('The mailbox server returned an unexpected response.', $exception->getMessage());
            self::assertNotNull($exception->getPrevious(), 'The library parse error is kept as the cause.');
        }
    }

    public function testListReadsLiteralAndEscapedFolderNames(): void
    {
        $transport = $this->scripted(
            self::HANDSHAKE
            . "* LIST () \"/\" {10}\r\nParish \"A\"\r\n"
            . "* LIST () \"/\" \"Back\\\\slash \\\"B\\\"\"\r\n"
            . "* LIST (\\Noselect) \"/\" NIL\r\n"
            . "A0003 OK LIST completed\r\n"
        );
        $mailbox = new ImapEngineMailbox($this->config(), $transport);

        self::assertSame(['Parish "A"', 'Back\\slash "B"'], $mailbox->listFolders());
    }

    public function testCopyUidAcceptsASingleUidRange(): void
    {
        $transport = $this->scripted(
            self::HANDSHAKE
            . "A0003 OK SELECT completed\r\n"
            . "A0004 OK [COPYUID 9 77:77 150:150] MOVE completed\r\n"
        );
        $mailbox = new ImapEngineMailbox($this->config(), $transport);

        $receipt = $mailbox->moveWithReceipt(77, 'Processed');

        self::assertSame(9, $receipt?->destinationUidValidity);
        self::assertSame(150, $receipt?->destinationUid);
    }

    public function testCopyUidForSeveralMessagesIsRejected(): void
    {
        $transport = $this->scripted(
            self::HANDSHAKE
            . "A0003 OK SELECT completed\r\n"
            . "* OK [COPYUID 9 77:78 150:151] Moved\r\n"
            . "A0004 OK MOVE completed\r\n"
        );
        $mailbox = new ImapEngineMailbox($this->config(), $transport);

        $this->expectException(ProtocolError::class);
        $mailbox->moveWithReceipt(77, 'Processed');
    }

    public function testReplyMapsResponseCodesAndTypes(): void
    {
        $reply = new ImapReply(
            'OK',
            [
                ['*', 'OK', ['UIDVALIDITY', '7'], 'valid'],
                ['*', 'search', '1', '2'],
                ['*', '3', 'EXPUNGE'],
            ],
            ['TAG4', 'OK', ['COPYUID', '7', '1', '2'], 'done']
        );

        self::assertTrue($reply->ok());
        self::assertSame([['*', 'search', '1', '2']], $reply->untaggedOfType('SEARCH'));
        self::assertSame([['UIDVALIDITY', '7']], $reply->responseCodes('uidvalidity'));
        self::assertSame([['COPYUID', '7', '1', '2']], $reply->responseCodes('COPYUID'));
        self::assertFalse((new ImapReply('NO', []))->ok());
    }

    /** @return array<string, array{mixed, string}> */
    public static function constantValues(): array
    {
        return [
            'not defined' => [null, ImapClients::IMAPENGINE],
            'legacy' => ['legacy', ImapClients::LEGACY],
            'padded mixed case' => [' Legacy ', ImapClients::LEGACY],
            'explicit default' => ['IMAPENGINE', ImapClients::IMAPENGINE],
        ];
    }

    #[DataProvider('constantValues')]
    public function testClientConstantSelectsTheClient(mixed $value, string $expected): void
    {
        self::assertSame($expected, ImapClients::parse($value));
    }

    public function testUnknownClientConstantIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImapClients::parse('webklex');
    }

    public function testNonStringClientConstantIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImapClients::parse(true);
    }

    public function testLibraryClassesResolveByName(): void
    {
        self::assertStringEndsWith(
            'DirectoryTree\\ImapEngine\\Connection\\ImapConnection',
            ImapEngine::className('Connection\\ImapConnection')
        );

        $this->expectException(RuntimeException::class);
        ImapEngine::className('NoSuchClass');
    }

    private function scripted(string $incoming): ScriptedTransport
    {
        return new ScriptedTransport($incoming, imapEngineTags: true);
    }

    private function config(): MailboxConnectionConfig
    {
        return new MailboxConnectionConfig(
            host: 'imap.example.test',
            port: 993,
            encryption: MailboxEncryption::SSL,
            username: 'events@example.test',
            password: 'test-secret'
        );
    }
}
