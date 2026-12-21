<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake;

use ADCT\ParishIntake\Intake\MailboxCheckReport;
use PHPUnit\Framework\TestCase;

final class MailboxCheckReportTest extends TestCase
{
    public function testTheSentenceNeverClaimsAnUncheckedMailboxWasChecked(): void
    {
        self::assertSame('1 mailbox was checked.', (new MailboxCheckReport(1))->sentence());
        self::assertSame('No mailbox was checked. No mailbox is set up.', (new MailboxCheckReport(0))->sentence());
        self::assertSame(
            '2 mailboxes were checked. 3 could not be read: see Last error under Sources.'
            . ' 4 not checked: waiting to try again after a failure. 5 not checked: the run ended before reaching it.'
            . ' 6 not checked: the mailbox is switched off, or its source is not Active.',
            (new MailboxCheckReport(2, 3, 4, 5, 6))->sentence()
        );
    }

    public function testOnlyARunThatReadEveryActiveMailboxIsClean(): void
    {
        self::assertTrue((new MailboxCheckReport(1, switchedOff: 1))->isClean());
        foreach ([new MailboxCheckReport(0), new MailboxCheckReport(1, 1), new MailboxCheckReport(1, 0, 1), new MailboxCheckReport(1, 0, 0, 1)] as $report) {
            self::assertFalse($report->isClean(), $report->toQuery());
        }
    }

    public function testItSurvivesTheRedirectAndIgnoresAnythingElseInTheAddress(): void
    {
        self::assertEquals(new MailboxCheckReport(2, 3, 4, 5, 6), MailboxCheckReport::fromQuery((new MailboxCheckReport(2, 3, 4, 5, 6))->toQuery()));
        foreach (['', '1', '1-0-0-0', '1-0-0-0-0-0', '1-0-0-0-x', "1-0-0-0-0\n", '99999-0-0-0-0', '<b>'] as $value) {
            self::assertNull(MailboxCheckReport::fromQuery($value), $value);
        }
    }
}
