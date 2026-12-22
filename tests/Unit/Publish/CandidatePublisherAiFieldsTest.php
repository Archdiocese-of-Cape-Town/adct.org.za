<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Publish;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\PublicationAuthorityInterface;
use ADCT\ParishIntake\Publish\ReviewRequiredPublicationAuthority;
use ADCT\ParishIntake\Publish\VerifiedContactPublicationAuthority;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CandidatePublisherTest.php';

/** ADR 0032: an AI-filled title, date, time or venue never publishes on an authority's word alone. */
final class CandidatePublisherAiFieldsTest extends TestCase
{
    public function testTheVerifiedContactAuthorityPublishesAChangeWithNoAiKeyFields(): void
    {
        $store = new RecordingPublicationStore($this->contactChange(['description']));

        self::assertSame(34, $this->publisher($store, new VerifiedContactPublicationAuthority())->publish(7));
        self::assertSame('contact@example.test', $store->publication->actor);
    }

    /** @param list<string> $aiFields */
    #[DataProvider('aiKeyFieldsUnderEachAuthority')]
    public function testNoAuthorityPublishesAChangeWhoseKeyFieldsTheAiFilled(PublicationAuthorityInterface $authority, array $aiFields): void
    {
        $store = new RecordingPublicationStore($this->contactChange($aiFields));

        try {
            $this->publisher($store, $authority)->publish(7);
            self::fail('An AI-filled key field published without a person.');
        } catch (DomainException $refusal) {
            self::assertStringContainsString('dean, reviewer or self approval', $refusal->getMessage());
        }
        self::assertNull($store->publication);
    }

    /** @return iterable<string, array{0: PublicationAuthorityInterface, 1: list<string>}> */
    public static function aiKeyFieldsUnderEachAuthority(): iterable
    {
        foreach (['verified contact' => new VerifiedContactPublicationAuthority(), 'review required' => new ReviewRequiredPublicationAuthority()] as $name => $authority) {
            foreach (['title', 'event_date', 'event_time', 'venue'] as $field) {
                yield $name . ', AI ' . $field => [$authority, [$field]];
            }
        }
    }

    public function testAnAuthorityThatAllowsEverythingIsStillRefused(): void
    {
        $asked = false;
        $authority = new class ($asked) implements PublicationAuthorityInterface {
            public function __construct(private bool &$asked)
            {
            }

            public function allowsContactChange(array $row, \ADCT\ParishIntake\Core\Directory\SenderLookupResult $sender): bool
            {
                $this->asked = true;

                return true;
            }
        };
        $store = new RecordingPublicationStore($this->contactChange(['event_date']));

        $this->expectException(DomainException::class);
        try {
            $this->publisher($store, $authority)->publish(7);
        } finally {
            self::assertFalse($asked, 'the AI check comes before the authority is asked');
        }
    }

    /** @param list<string> $aiFields */
    #[DataProvider('humanRoutes')]
    public function testAPersonsApprovalPublishesAnAiFilledCandidate(string $via): void
    {
        $row = $this->contactChange(['title', 'event_date', 'event_time', 'venue']);
        $row['approved_via'] = $via;
        $row['approved_by'] = 'dean@example.test';
        $store = new RecordingPublicationStore($row);

        self::assertSame(34, $this->publisher($store, new VerifiedContactPublicationAuthority())->publish(7));
        self::assertSame('dean@example.test', $store->publication->actor);
    }

    /** @return iterable<string, array{0: string}> */
    public static function humanRoutes(): iterable
    {
        yield 'dean' => ['dean'];
        yield 'reviewer' => ['reviewer'];
        yield 'self' => ['self'];
    }

    private function publisher(RecordingPublicationStore $store, PublicationAuthorityInterface $authority): CandidatePublisher
    {
        return new CandidatePublisher(
            $store,
            new EventValidator(new DateTimeZone('Africa/Johannesburg')),
            $authority,
            new FakeContactStore(['contact@example.test' => [['parish_id' => 3, 'trust' => SenderTrust::VERIFIED]]])
        );
    }

    /**
     * @param list<string> $aiFields
     * @return array<string, mixed>
     */
    private function contactChange(array $aiFields): array
    {
        return [
            'id' => '7', 'status' => 'awaiting_approval', 'approved_via' => 'contact_change',
            'approved_by' => 'contact@example.test', 'approved_at' => '2026-12-13 09:00:00',
            'match_kind' => 'update', 'match_event_id' => '34', 'parish_id' => '3',
            'fields' => json_encode([
                'title' => 'Sample event', 'description' => 'Anonymised details.', 'event_date' => '2026-12-20',
                'event_time' => '09:00', 'venue' => 'Fixture Hall', 'ai_fields_filled' => $aiFields,
            ], JSON_THROW_ON_ERROR),
            'recurrence' => null,
        ];
    }
}
