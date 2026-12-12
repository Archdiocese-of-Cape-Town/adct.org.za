<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Integration\Imap;

use ADCT\ParishIntake\Intake\Imap\ImapClients;
use ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Intake\Imap\MailboxInterface;

/** Opens GreenMail mailboxes through the plugin's IMAP adapter (ADR 0027). */
trait GreenMailClients
{
    private function openMailbox(MailboxConnectionConfig $config): MailboxInterface
    {
        return ImapClients::open($config);
    }

    /**
     * Sends plain IMAP commands for setup the mailbox port does not offer (e.g. DELETE).
     *
     * @param list<string> $commands
     */
    private function rawImap(string $host, int $port, string $username, string $password, array $commands): void
    {
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errorNumber, $errorMessage, 5);
        self::assertIsResource($socket, 'GreenMail IMAP is not reachable: ' . $errorMessage);
        stream_set_timeout($socket, 10);

        try {
            $greeting = fgets($socket);
            self::assertIsString($greeting);
            self::assertStringStartsWith('* OK', $greeting);
            $login = sprintf('LOGIN "%s" "%s"', addcslashes($username, '"\\'), addcslashes($password, '"\\'));

            foreach ([$login, ...$commands, 'LOGOUT'] as $index => $command) {
                $tag = 'R' . ($index + 1);
                fwrite($socket, $tag . ' ' . $command . "\r\n");

                do {
                    $line = fgets($socket);
                    self::assertIsString($line, 'GreenMail closed the IMAP connection.');
                } while (! str_starts_with($line, $tag . ' '));

                self::assertStringStartsWith($tag . ' OK', $line, 'GreenMail refused: ' . $command);
            }
        } finally {
            fclose($socket);
        }
    }
}
