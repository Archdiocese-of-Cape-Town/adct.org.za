<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Ingestion;

use ADCT\ParishIntake\Core\Ingestion\MessageIdentifier;
use PHPUnit\Framework\TestCase;

final class MessageIdentifierTest extends TestCase
{
    public function testMessageIdFallsBackToTheImapUidWhenMissing(): void
    {
        self::assertSame('<a@example.test>', MessageIdentifier::fromMessageId(' <a@example.test> ', 1, 2));
        self::assertSame('imap:1:2', MessageIdentifier::fromMessageId(null, 1, 2));
    }

    public function testAReusedMessageIdIsDisambiguatedByItsContentHash(): void
    {
        $hash = str_repeat('ab', 32);

        self::assertSame(
            '<a@example.test>#abababababababab',
            MessageIdentifier::withContentHash('<a@example.test>', $hash)
        );
        self::assertNotSame(
            MessageIdentifier::withContentHash('<a@example.test>', $hash),
            MessageIdentifier::withContentHash('<a@example.test>', str_repeat('cd', 32))
        );
    }

    public function testADisambiguatedIdentifierStaysWithinTheColumnLimit(): void
    {
        $identifier = MessageIdentifier::withContentHash(str_repeat('x', 191), str_repeat('ab', 32));

        self::assertStringStartsWith('sha256:', $identifier);
        self::assertLessThanOrEqual(191, strlen($identifier));
    }
}
