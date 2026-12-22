<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Imap;

/**
 * One command's outcome as plain values: atoms and strings stay strings, lists and response
 * codes become arrays, NIL becomes null. `* OK [UIDVALIDITY 7] x` is ['*', 'OK', ['UIDVALIDITY', '7'], 'x'].
 */
final readonly class ImapReply
{
    /**
     * @param list<list<mixed>> $untagged
     * @param list<mixed> $tagged
     */
    public function __construct(
        public string $status,
        public array $untagged,
        public array $tagged = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->status === 'OK';
    }

    /** @return list<list<mixed>> Untagged responses of one type, e.g. SEARCH or LIST. */
    public function untaggedOfType(string $type): array
    {
        return array_values(array_filter(
            $this->untagged,
            static fn (array $response): bool => is_string($response[1] ?? null)
                && strcasecmp($response[1], $type) === 0
        ));
    }

    /** @return list<list<mixed>> Response codes such as [COPYUID 1 2 3], from tagged and untagged replies. */
    public function responseCodes(string $name): array
    {
        $codes = [];

        foreach ([$this->tagged, ...$this->untagged] as $response) {
            $code = $response[2] ?? null;

            if (is_array($code) && is_string($code[0] ?? null) && strcasecmp($code[0], $name) === 0) {
                $codes[] = array_values($code);
            }
        }

        return $codes;
    }
}
