<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

use Exception;
use InvalidArgumentException;

ImapEngine::alias('Connection\\ImapConnection', ImapEngineConnectionBase::class);

/**
 * ImapEngine's connection (command framing, tokenizer, parser) with two additions it lacks:
 * every reply's untagged responses (Dovecot sends COPYUID untagged after UID MOVE), and NO/BAD
 * returned as a status instead of a library exception.
 */
final class ImapEngineConnection extends ImapEngineConnectionBase
{
    public function __construct(ImapEngineStream $stream)
    {
        parent::__construct($stream);
    }

    /** No implicit LOGOUT on garbage collection; ImapEngineMailbox::close() logs out. */
    public function __destruct()
    {
    }

    /** Opens the stream and returns the greeting status: OK or PREAUTH. */
    public function greet(): string
    {
        $this->setParser($this->newParser($this->stream));
        $this->stream->open('tcp', '', 0, 0);

        return $this->guard(function (): string {
            $status = '';
            $this->assertNextResponse(
                static fn (object $response): bool => true,
                static function (object $response) use (&$status): bool {
                    $tokens = self::plain($response);
                    $status = is_string($tokens[1] ?? null) ? strtoupper($tokens[1]) : '';

                    return ($tokens[0] ?? null) === '*' && in_array($status, ['OK', 'PREAUTH'], true);
                },
                static fn (): ProtocolError => new ProtocolError('The mail server sent an unexpected greeting.')
            );

            return $status;
        });
    }

    /** @param list<string> $arguments Already quoted where needed. */
    public function execute(string $command, array $arguments = []): ImapReply
    {
        if (! $this->stream->opened()) {
            throw new ProtocolError('The mailbox connection is closed.');
        }

        foreach ([$command, ...$arguments] as $part) {
            if (preg_match('/[\x00\r\n]/', $part) === 1) {
                throw new InvalidArgumentException('The IMAP command contains an unsupported control character.');
            }
        }

        return $this->guard(function () use ($command, $arguments): ImapReply {
            $tag = null;
            $this->send($command, $arguments, $tag);
            $status = 'OK';
            $tagged = null;

            try {
                $tagged = $this->assertTaggedResponse(
                    (string) $tag,
                    static function (object $response) use (&$status, &$tagged): ImapCommandRefused {
                        $tagged = $response;
                        $tokens = self::plain($response);
                        $status = is_string($tokens[1] ?? null) ? strtoupper($tokens[1]) : 'BAD';

                        return new ImapCommandRefused();
                    }
                );
            } catch (ImapCommandRefused) {
                // The tagged NO/BAD has been read; the connection is still in step.
            }

            $untagged = [];

            foreach ($this->result?->responses()->all() ?? [] as $response) {
                $tokens = self::plain($response);

                if (($tokens[0] ?? null) === '*') {
                    $untagged[] = $tokens;
                }
            }

            return new ImapReply($status, $untagged, $tagged === null ? [] : self::plain($tagged));
        });
    }

    /** Library connection errors stay typed, parse errors become ProtocolError; our own errors pass through. */
    private function guard(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (MailboxException | InvalidArgumentException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            $name = basename(str_replace('\\', '/', $exception::class));

            throw match ($name) {
                'ImapConnectionTimedOutException' => new Timeout($exception),
                'ImapConnectionClosedException', 'ImapConnectionFailedException' => new ConnectionFailed($exception),
                default => new ProtocolError(previous: $exception),
            };
        }
    }

    /** Converts a library response, list or token to plain values (see ImapReply). */
    private static function plain(object $item): mixed
    {
        if (method_exists($item, 'tokens')) {
            return array_map(static fn (object $token): mixed => self::plain($token), $item->tokens());
        }

        if (str_ends_with($item::class, '\\Nil')) {
            return null;
        }

        return (string) $item->value;
    }
}
