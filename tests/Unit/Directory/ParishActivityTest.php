<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

use ADCT\ParishIntake\Directory\ParishActivity;
use ADCT\ParishIntake\Directory\ParishRepository;
use ADCT\ParishIntake\Tests\Unit\Confirm\ReplyDatabase;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** ADR 0030: when a parish and its contacts were last heard from only ever moves forward. */
final class ParishActivityTest extends TestCase
{
    public function testAnEmailCountsForEveryParishTheAddressIsALinkedContactOf(): void
    {
        $database = new ReplyDatabase();

        (new ParishActivity($database))->heardFrom(' Office@StMary.example.test ', new DateTimeImmutable('2026-10-12 09:15:00', new DateTimeZone('Africa/Johannesburg')));

        self::assertSame([
            'UPDATE `wp_adct_pi_parishes` p JOIN `wp_adct_pi_parish_contacts` c ON c.parish_id = p.id'
            . " SET c.last_seen_at = GREATEST(COALESCE(c.last_seen_at, '2026-10-12 07:15:00'), '2026-10-12 07:15:00'),"
            . " p.last_received_at = GREATEST(COALESCE(p.last_received_at, '2026-10-12 07:15:00'), '2026-10-12 07:15:00')"
            . " WHERE c.email = 'office@stmary.example.test' AND c.trust IN ('unknown', 'verified')",
        ], $database->writes);
    }

    public function testAMissingOrMalformedSenderChangesNothing(): void
    {
        $database = new ReplyDatabase();
        $activity = new ParishActivity($database);

        $activity->heardFrom('', new DateTimeImmutable());
        $activity->heardFrom('not an address', new DateTimeImmutable());
        $activity->heardFromPortal(0, 'office@stmary.example.test', new DateTimeImmutable());

        self::assertSame([], $database->writes);
    }

    public function testAPortalSubmissionCountsForItsParishAndTheContactsRowThere(): void
    {
        $database = new ReplyDatabase();

        (new ParishActivity($database))->heardFromPortal(4, 'Office@StMary.example.test', new DateTimeImmutable('2026-10-12 07:15:00', new DateTimeZone('UTC')));

        self::assertCount(2, $database->writes);
        self::assertStringContainsString("SET last_received_at = GREATEST(COALESCE(last_received_at, '2026-10-12 07:15:00'), '2026-10-12 07:15:00') WHERE id = 4", $database->writes[0]);
        self::assertStringContainsString("WHERE parish_id = 4 AND email = 'office@stmary.example.test'", $database->writes[1]);
    }

    public function testTheOverdueReportReadsActiveParishesWithWhenTheyWereLastHeardFrom(): void
    {
        $database = new ReplyDatabase();
        $database->results = ['p.last_received_at' => [['id' => '4', 'name' => 'St Mary']]];

        self::assertSame([['id' => '4', 'name' => 'St Mary']], (new ParishRepository($database))->findForMonitoring());
        $sql = $database->read('p.last_received_at');
        self::assertStringContainsString("WHERE p.status = 'active'", $sql);
        self::assertStringContainsString("c.receives_reminders = 1 AND c.trust IN ('unknown', 'verified')) AS reminder_contacts", $sql);
    }
}
