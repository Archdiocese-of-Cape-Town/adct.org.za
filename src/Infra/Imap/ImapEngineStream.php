<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Imap;

use ADCT\ParishIntake\Core\Ingestion\Imap\MailboxConnectionConfig;
use ADCT\ParishIntake\Core\Ingestion\Imap\MessageTooLarge;
use ADCT\ParishIntake\Core\Ingestion\Imap\TransportInterface;

ImapEngine::alias('Connection\\Streams\\StreamInterface', ImapEngineStreamContract::class);

/**
 * Feeds ImapEngine's parser from our transport, which owns TLS verification, timeouts and the
 * 1 MiB line cap. A literal over the message-size limit closes the connection before it is read.
 */
final class ImapEngineStream implements ImapEngineStreamContract
{
    private bool $open = false;

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly MailboxConnectionConfig $config,
    ) {
    }

    /** Host, port and context come from the config; ImapEngine's own socket options are ignored. */
    public function open(string $transport, string $host, int $port, int $timeout, array $options = []): bool
    {
        $this->transport->connect($this->config);
        $this->open = true;

        return true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->transport->close();
    }

    public function read(int $length): string|false
    {
        if (! $this->open) {
            return false;
        }

        if ($length > $this->config->maxMessageSizeBytes) {
            // The rest of the literal is never read, so the connection cannot be reused.
            $this->close();
            throw new MessageTooLarge($length, $this->config->maxMessageSizeBytes, false);
        }

        return $this->transport->readBytes($length);
    }

    public function fgets(): string|false
    {
        return $this->open ? $this->transport->readLine() : false;
    }

    public function fwrite(string $data): int|false
    {
        if (! $this->open) {
            return false;
        }

        $this->transport->write($data);

        return strlen($data);
    }

    public function meta(): array
    {
        return [];
    }

    public function opened(): bool
    {
        return $this->open;
    }

    public function setTimeout(int $seconds): bool
    {
        return true;
    }

    public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int
    {
        $this->transport->enableTls();

        return true;
    }
}
