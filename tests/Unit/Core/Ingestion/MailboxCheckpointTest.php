<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Ingestion;

use ADCT\ParishIntake\Core\Ingestion\MailboxCheckpoint;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class MailboxCheckpointTest extends TestCase
{
    public function testCheckpointRoundTripsUidValidityAndLastUid(): void
    {
        $checkpoint = new MailboxCheckpoint(12345, 67);

        self::assertSame(
            '{"uidvalidity":12345,"last_uid":67,"scan_complete":false}',
            $checkpoint->toJson()
        );
        self::assertEquals($checkpoint, MailboxCheckpoint::fromJson($checkpoint->toJson()));
    }

    public function testLegacyCheckpointIsTreatedAsAnIncompleteScan(): void
    {
        $checkpoint = MailboxCheckpoint::fromJson('{"uidvalidity":12345,"last_uid":67}');

        self::assertNotNull($checkpoint);
        self::assertFalse($checkpoint->scanComplete);
    }

    public function testUidValidityChangeResetsTheLastUid(): void
    {
        $checkpoint = new MailboxCheckpoint(12345, 67);

        self::assertEquals(new MailboxCheckpoint(54321, 0), $checkpoint->forUidValidity(54321));
        self::assertSame($checkpoint, $checkpoint->forUidValidity(12345));
    }

    public function testCheckpointAdvancesOnlyToAHigherUid(): void
    {
        $checkpoint = new MailboxCheckpoint(12345, 67);

        self::assertEquals(new MailboxCheckpoint(12345, 70), $checkpoint->advanceTo(70));
        self::assertSame($checkpoint, $checkpoint->advanceTo(67));
    }

    public function testScanCanBeMarkedInProgressAndComplete(): void
    {
        $checkpoint = new MailboxCheckpoint(12345, 67, true);

        self::assertEquals(new MailboxCheckpoint(12345, 67), $checkpoint->beginScan());
        self::assertEquals(new MailboxCheckpoint(12345, 67, true), $checkpoint->completeScan());
        self::assertFalse($checkpoint->advanceTo(70)->scanComplete);
    }

    public function testMessageFailuresRoundTripAndAreCountedPerUid(): void
    {
        $checkpoint = (new MailboxCheckpoint(12345, 67))
            ->withAttemptStarted(70, 'Processing stopped before it finished')
            ->withFailureReason(70, "Runtime\nException")
            ->withAttemptStarted(70, 'Processing stopped before it finished')
            ->withAttemptStarted(68, 'Processing stopped before it finished');

        self::assertSame(2, $checkpoint->failedAttempts(70));
        self::assertSame(1, $checkpoint->failedAttempts(68));
        self::assertSame(0, $checkpoint->failedAttempts(69));
        self::assertSame(
            '{"uidvalidity":12345,"last_uid":67,"scan_complete":false,"message_failures":'
            . '{"68":{"attempts":1,"error":"Processing stopped before it finished"},'
            . '"70":{"attempts":2,"error":"Processing stopped before it finished"}}}',
            $checkpoint->toJson()
        );
        self::assertEquals($checkpoint, MailboxCheckpoint::fromJson($checkpoint->toJson()));
        self::assertSame('Runtime Exception', (new MailboxCheckpoint(1, 0))
            ->withFailureReason(5, "Runtime\nException")->lastFailure(5));
    }

    public function testMessageFailuresAreDroppedOnSuccessAdvanceAndUidValidityChange(): void
    {
        $checkpoint = (new MailboxCheckpoint(12345, 67))
            ->withAttemptStarted(68, 'x')
            ->withAttemptStarted(70, 'x');

        self::assertSame([70], array_keys($checkpoint->withoutFailure(68)->messageFailures));
        self::assertSame([70], array_keys($checkpoint->advanceTo(69)->messageFailures));
        self::assertSame([70], array_keys($checkpoint->completeScan()->beginScan()->advanceTo(68)->messageFailures));
        self::assertSame([], $checkpoint->forUidValidity(54321)->messageFailures);
    }

    public function testMalformedMessageFailureIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);

        MailboxCheckpoint::fromJson(
            '{"uidvalidity":12345,"last_uid":4,"message_failures":{"3":{"attempts":1,"error":"x"}}}'
        );
    }

    public function testEmptyStoredCheckpointMeansNoPreviousPoll(): void
    {
        self::assertNull(MailboxCheckpoint::fromJson(null));
        self::assertNull(MailboxCheckpoint::fromJson(''));
    }

    public function testMalformedCheckpointIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);

        MailboxCheckpoint::fromJson('{"uidvalidity":"unknown","last_uid":4}');
    }
}
