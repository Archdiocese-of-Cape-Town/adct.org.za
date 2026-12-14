<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Sources;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Sources\Source;
use ADCT\ParishIntake\Core\Sources\SourceRole;
use ADCT\ParishIntake\Core\Sources\SourceStatus;
use ADCT\ParishIntake\Core\Sources\SourceType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SourceTest extends TestCase
{
    public function testEverySourceTypeValidatesItsIdentifierShape(): void
    {
        self::assertSame(
            'office@example.test',
            (new Source(0, 7, SourceType::EMAIL, ' Office@Example.Test '))->identifier
        );

        foreach ([
            SourceType::ICS,
            SourceType::PDF_URL,
            SourceType::FACEBOOK_PAGE,
            SourceType::RSS,
            SourceType::WEB_PAGE,
        ] as $type) {
            self::assertSame(
                'https://example.test/source',
                (new Source(0, null, $type, ' https://example.test/source '))->identifier
            );
        }

        self::assertSame(
            'Forwarded parish bulletin',
            (new Source(0, 7, SourceType::WHATSAPP_FORWARD, ' Forwarded parish bulletin '))->identifier
        );
        self::assertSame(
            'Manual entry',
            (new Source(0, null, SourceType::MANUAL, ' Manual entry '))->identifier
        );
    }

    public function testInvalidIdentifiersAreRejectedForEachType(): void
    {
        $invalidIdentifiers = [
            [SourceType::EMAIL, 'not-an-email'],
            [SourceType::ICS, 'ftp://example.test/calendar.ics'],
            [SourceType::PDF_URL, 'https://'],
            [SourceType::FACEBOOK_PAGE, 'javascript:alert(1)'],
            [SourceType::RSS, 'http://user:password@example.test/feed'],
            [SourceType::WEB_PAGE, 'https://example.test/' . str_repeat('a', 200)],
            [SourceType::WHATSAPP_FORWARD, ''],
            [SourceType::MANUAL, "Manual\x01entry"],
        ];

        foreach ($invalidIdentifiers as [$type, $identifier]) {
            try {
                new Source(0, null, $type, $identifier);
                self::fail('An invalid identifier was accepted for ' . $type . '.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testSourceTypeRoleStatusAndPollIntervalAreValidated(): void
    {
        self::assertSame(8, count(SourceType::values()));
        self::assertSame(SourceRole::MONITORED, (new Source(0, 1, SourceType::EMAIL, 'office@example.test'))->role);
        self::assertSame(SourceStatus::ACTIVE, (new Source(0, 1, SourceType::EMAIL, 'office@example.test'))->status);
        self::assertSame(
            Source::DEFAULT_POLL_INTERVAL_MINUTES,
            (new Source(0, 1, SourceType::EMAIL, 'office@example.test'))->pollIntervalMinutes
        );
        self::assertSame(
            Source::MINIMUM_POLL_INTERVAL_MINUTES,
            (new Source(0, 1, SourceType::EMAIL, 'office@example.test', pollIntervalMinutes: 10))->pollIntervalMinutes
        );
        self::assertNull((new Source(0, 1, SourceType::MANUAL, 'Manual entry'))->pollIntervalMinutes);

        foreach ([
            ['unsupported', 'source@example.test', SourceRole::MONITORED, SourceStatus::ACTIVE, null],
            [SourceType::EMAIL, 'source@example.test', 'primary', SourceStatus::ACTIVE, null],
            [SourceType::EMAIL, 'source@example.test', SourceRole::MONITORED, 'unknown', null],
            [SourceType::EMAIL, 'source@example.test', SourceRole::MONITORED, SourceStatus::ACTIVE, 9],
        ] as [$type, $identifier, $role, $status, $interval]) {
            try {
                new Source(
                    0,
                    null,
                    $type,
                    $identifier,
                    $role,
                    $status,
                    $interval
                );
                self::fail('An invalid source field was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /** ADR 0031, 0033: every source the plugin fetches is https only; a web page source (not fetched) is not. */
    public function testCalendarPdfAndWebFeedSourcesAreHttpsOnly(): void
    {
        foreach ([SourceType::ICS, SourceType::PDF_URL, SourceType::RSS] as $type) {
            // Checked when saved, not when a stored row loads (an older http row must still load).
            self::assertSame('http://example.test/calendar.ics', (new Source(3, 1, $type, 'http://example.test/calendar.ics'))->identifier);
            SourceType::assertHttpsFeed($type, ' https://example.test/calendar.ics');
            try {
                SourceType::assertHttpsFeed($type, 'http://example.test/calendar.ics');
                self::fail('A plain-http feed was accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('Calendar, PDF and web feed (RSS) sources need an https:// address.', $failure->getMessage());
            }
        }
        self::assertTrue((new Source(0, 1, SourceType::RSS, 'https://example.test/feed'))->isFeed());
        self::assertFalse((new Source(0, 1, SourceType::FACEBOOK_PAGE, 'https://facebook.com/parish'))->isFeed());
        self::assertSame('http://example.test/page', (new Source(0, 1, SourceType::WEB_PAGE, 'http://example.test/page'))->identifier);
        SourceType::assertHttpsFeed(SourceType::WEB_PAGE, 'http://example.test/page');
    }

    public function testOnlyATrustedLiveParishFeedLooksLikeAVerifiedContact(): void
    {
        $trusted = new Source(12, 4, SourceType::ICS, 'https://example.test/c.ics', trusted: true);
        self::assertSame('source:12', $trusted->actor());
        self::assertTrue($trusted->isFeed());
        self::assertSame(SenderTrust::VERIFIED, $trusted->asSender()->trust);
        self::assertSame([4], $trusted->asSender()->parishIds);

        foreach ([
            new Source(12, 4, SourceType::ICS, 'https://example.test/c.ics'),
            new Source(12, null, SourceType::ICS, 'https://example.test/c.ics', trusted: true),
            new Source(12, 4, SourceType::ICS, 'https://example.test/c.ics', status: SourceStatus::PAUSED, trusted: true),
            new Source(12, 4, SourceType::RSS, 'https://example.test/feed', trusted: true),
        ] as $source) {
            self::assertSame(SenderTrust::UNKNOWN, $source->asSender()->trust);
            self::assertSame([], $source->asSender()->parishIds);
        }
    }
}
