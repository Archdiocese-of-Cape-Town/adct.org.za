<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Ingestion;

use ADCT\ParishIntake\Core\Ingestion\MessageContentHasher;
use PHPUnit\Framework\TestCase;

final class MessageContentHasherTest extends TestCase
{
    public function testNormalisesLineEndingsAndWhitespace(): void
    {
        $hasher = new MessageContentHasher();

        self::assertSame(
            $hasher->hash("A notice.\r\n \tSecond line.\r\n\r\n\r\n"),
            $hasher->hash("A notice.\nSecond line.\n\n")
        );
    }

    public function testAttachmentOrderDoesNotChangeTheContentHash(): void
    {
        $hasher = new MessageContentHasher();
        $first = hash('sha256', 'poster one');
        $second = hash('sha256', 'poster two');

        self::assertSame(
            $hasher->hash('Example event', [$first, $second]),
            $hasher->hash('Example event', [$second, $first])
        );
    }

    public function testAttachmentContentChangesTheContentHash(): void
    {
        $hasher = new MessageContentHasher();

        self::assertNotSame(
            $hasher->hash('Example event', [hash('sha256', 'first poster')]),
            $hasher->hash('Example event', [hash('sha256', 'second poster')])
        );
    }

    public function testTheSenderIsPartOfTheIdentityWhenGiven(): void
    {
        $hasher = new MessageContentHasher();

        self::assertNotSame(
            $hasher->hash('Example event', [], 'one@example.test'),
            $hasher->hash('Example event', [], 'two@example.test')
        );
        self::assertSame(
            $hasher->hash('Example event', [], ' One@Example.test '),
            $hasher->hash('Example event', [], 'one@example.test')
        );
        self::assertNotSame($hasher->hash('Example event'), $hasher->hash('Example event', [], ''));
    }

    public function testTheSubjectIsPartOfTheIdentityWhenGiven(): void
    {
        $hasher = new MessageContentHasher();
        $poster = [hash('sha256', 'poster')];

        self::assertNotSame(
            $hasher->hash('Please see attached', $poster, 'sec@example.test', 'Parish fete 12 May'),
            $hasher->hash('Please see attached', $poster, 'sec@example.test', 'Fete POSTPONED to 19 May')
        );
        self::assertNotSame(
            $hasher->hash('Sent from my iPhone', [], 'sec@example.test', 'Fete cancelled'),
            $hasher->hash('Sent from my iPhone', [], 'sec@example.test', 'Fete moved')
        );
    }

    public function testTheSameSubjectStillDeduplicatesWhateverItsSpacingOrCase(): void
    {
        $hasher = new MessageContentHasher();

        self::assertSame(
            $hasher->hash('Body', [], 'sec@example.test', "Parish fete\r\n  12 May"),
            $hasher->hash('Body', [], 'sec@example.test', ' PARISH FETE 12 may ')
        );
    }

    public function testTheSubjectChangesTheHashVersionSoOlderHashesNeverMatchByAccident(): void
    {
        $hasher = new MessageContentHasher();

        self::assertNotSame(
            $hasher->hash('Body', [], 'sec@example.test'),
            $hasher->hash('Body', [], 'sec@example.test', '')
        );
        self::assertSame(
            hash('sha256', '{"version":3,"body":"Body","attachments":[],"sender":"sec@example.test","subject":"fete"}'),
            $hasher->hash('Body', [], 'sec@example.test', 'Fete')
        );
    }
}
