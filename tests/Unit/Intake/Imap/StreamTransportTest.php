<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Imap;

use ADCT\ParishIntake\Intake\Imap\ConnectionFailed;
use ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Intake\Imap\MailboxEncryption;
use ADCT\ParishIntake\Intake\Imap\StreamTransport;
use PHPUnit\Framework\TestCase;

final class StreamTransportTest extends TestCase
{
    public function testAServerThatClosesTheConnectionIsAConnectionFailure(): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);

        if ($server === false) {
            self::markTestSkipped('A local socket is not available: ' . $errorMessage);
        }

        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $transport = new StreamTransport();
        $transport->connect(new MailboxConnectionConfig(
            host: '127.0.0.1',
            port: $port,
            encryption: MailboxEncryption::NONE,
            username: 'events@example.test',
            password: 'test-secret',
            readTimeout: 2,
            allowInsecureForTesting: true
        ));
        $peer = stream_socket_accept($server, 2);
        self::assertIsResource($peer);
        fwrite($peer, "* OK ready\r\n");
        fclose($peer);

        try {
            self::assertSame("* OK ready\r\n", $transport->readLine());
            $this->expectException(ConnectionFailed::class);
            $transport->readLine();
        } finally {
            $transport->close();
            fclose($server);
        }
    }
}
