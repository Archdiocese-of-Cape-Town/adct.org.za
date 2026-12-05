<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

ImapEngine::alias('Connection\\Streams\\StreamInterface', ImapEngineStreamContract::class);

/**
 * Feeds ImapEngine's parser from our transport, which owns TLS verification, timeouts and the
 * 1 MiB line cap. A literal over the message-size limit closes the connection before it is read.
 * The free text of status replies is made plain first: ImapEngine tokenizes it, so an unbalanced
 * quote, bracket, brace or angle bracket there would read on into the next lines.
 */
final class ImapEngineStream implements ImapEngineStreamContract
{
    private bool $open = false;

    /** False after a literal, until the line that carried it ends. */
    private bool $atLineStart = true;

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
        $this->atLineStart = true;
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

        $this->atLineStart = false;

        return $this->transport->readBytes($length);
    }

    public function fgets(): string|false
    {
        if (! $this->open) {
            return false;
        }

        $line = $this->transport->readLine();
        $isNewLine = $this->atLineStart;
        $this->atLineStart = str_ends_with($line, "\n");

        return $isNewLine ? self::plainStatusText($line) : $line;
    }

    /**
     * `tag|* OK|NO|BAD|BYE|PREAUTH [code] text` and `+ text`: keeps a well-formed leading response
     * code and blanks the characters ImapEngine would read as structure in the text.
     */
    private static function plainStatusText(string $line): string
    {
        if (preg_match('/\A(\S+ (?:OK|NO|BAD|BYE|PREAUTH)|\+)(?=[ \r\n])(.*?)(\r?\n)?\z/is', $line, $match) !== 1) {
            return $line;
        }

        [, $head, $rest] = $match;
        $code = '';

        if ($head !== '+' && preg_match('/\A( \[[^\]\r\n]*\])(.*)\z/s', $rest, $parts) === 1 && self::isPlainCode($parts[1])) {
            [, $code, $rest] = $parts;
        }

        return $head . $code . preg_replace('/[\x00-\x1F\x7F"()<>\[\]{}]/', ' ', $rest) . ($match[3] ?? '');
    }

    /** A response code ImapEngine can parse within the line: balanced quotes and parentheses only. */
    private static function isPlainCode(string $code): bool
    {
        $inner = substr($code, 2, -1);

        if (preg_match('/[\x00-\x1F\x7F<>{}\[]/', $inner) === 1 || substr_count($inner, '"') % 2 !== 0) {
            return false;
        }

        $depth = 0;

        foreach (str_split(preg_replace('/"[^"]*"/', '', $inner) ?? '') as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);

            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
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
