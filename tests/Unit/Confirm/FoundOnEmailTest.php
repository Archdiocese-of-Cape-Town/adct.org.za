<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\FoundOnEmail;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceType;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** ADR 0033: "found on X, publish?" with the usual Confirm (yes) and Deny (no) links, bound to the contact. */
final class FoundOnEmailTest extends TestCase
{
    public function testItAsksThePublishQuestionWithAYesAndNoLinkPerEventBoundToTheContact(): void
    {
        $tokens = new MemoryTokenStore();
        $email = $this->email($tokens)->compose('office@parish.example.test', self::source(), [
            ['id' => 31, 'fields' => ['title' => 'Feast Day Mass', 'event_date' => '2027-03-07', 'event_time' => '10:00'], 'link' => 'https://www.parish.example.test/news/feast'],
            ['id' => 32, 'fields' => ['title' => 'Choir concert'], 'link' => ''],
        ]);

        self::assertSame('office@parish.example.test', $email->recipient);
        self::assertSame('Found on parish.example.test: publish it? — Archdiocese of Cape Town', $email->subject);
        self::assertSame('found-on:12:31', $email->groupKey);
        self::assertSame(MailPriority::REMINDER_OR_DIGEST, $email->priority);
        self::assertStringContainsString('We found 2 events on parish.example.test.', $email->textBody);
        self::assertStringContainsString('Yes sends each one to your dean or the archdiocese for approval', $email->textBody);
        self::assertStringContainsString("Event 1: Feast Day Mass\nDate: 2027-03-07\nTime: 10:00\nVenue: Not given", $email->textBody);
        self::assertStringContainsString('Seen at: https://www.parish.example.test/news/feast', $email->textBody);
        self::assertSame(2, substr_count($email->textBody, 'Yes, publish: https://adct.example.test/t/'));
        $bindings = array_map(static fn ($record): array => [$record->binding->purpose, $record->binding->subjectType, $record->binding->subjectId, $record->binding->email], array_values($tokens->records));
        self::assertSame([
            [ActionTokenPurpose::CONFIRM, 'event_candidate', 31, 'office@parish.example.test'],
            [ActionTokenPurpose::DENY, 'event_candidate', 31, 'office@parish.example.test'],
            [ActionTokenPurpose::CONFIRM, 'event_candidate', 32, 'office@parish.example.test'],
            [ActionTokenPurpose::DENY, 'event_candidate', 32, 'office@parish.example.test'],
        ], $bindings);
    }

    public function testEverythingFromTheWebIsEscapedAndThePageAddressIsNeverALink(): void
    {
        $email = $this->email(new MemoryTokenStore())->compose('office@parish.example.test', self::source(), [
            ['id' => 31, 'fields' => ['title' => '<script>alert(1)</script>Mass', 'description' => '<a href="https://evil.test">win</a>'], 'link' => 'https://evil.test/"><b>'],
        ]);

        self::assertStringNotContainsString('<script>', $email->htmlBody);
        self::assertStringNotContainsString('<a href="https://evil.test', $email->htmlBody);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;Mass', $email->htmlBody);
        self::assertStringContainsString('Seen at: https://evil.test/&quot;&gt;&lt;b&gt;', $email->htmlBody);
        self::assertStringContainsString('We found this event on parish.example.test.', $email->textBody);
    }

    public function testItNeedsAnEvent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->email(new MemoryTokenStore())->compose('office@parish.example.test', self::source(), []);
    }

    private function email(MemoryTokenStore $tokens): FoundOnEmail
    {
        return new FoundOnEmail(new ActionTokenService($tokens, ConfirmDoubles::clock('2026-12-13 10:00:00')), static fn (string $token): string => 'https://adct.example.test/t/' . $token);
    }

    private static function source(): Source
    {
        return new Source(12, 4, SourceType::RSS, 'https://www.parish.example.test/feed/');
    }
}
