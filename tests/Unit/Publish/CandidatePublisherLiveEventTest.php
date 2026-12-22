<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Publish;

use ADCT\ParishIntake\Core\Events\EventValidator;
use ADCT\ParishIntake\Publish\CandidatePublisher;
use ADCT\ParishIntake\Publish\Publication;
use ADCT\ParishIntake\Publish\PublicationStore;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * An update, cancellation or postponement of an event that is already live starts from the live event and
 * overlays only what the notice stated. A bulletin line such as "CANCELLED: Youth Mass this Sunday" restates
 * neither the venue nor the contact, and must not erase them.
 */
final class CandidatePublisherLiveEventTest extends TestCase
{
    public function testACancellationChangesNothingButTheStatus(): void
    {
        $publication = $this->publish($this->row('cancellation', [
            'title' => 'CANCELLED: Youth Mass this Sunday',
            'description' => 'Bulletin snippet about this Sunday.',
            'event_date' => '2026-10-12',
            'event_time' => '18:00',
            'event_type' => 'mass',
            'featured' => false,
        ]));

        self::assertSame('cancelled', $publication->details->statusFlag);
        self::assertSame('Youth Mass', $publication->title);
        self::assertSame('Weekly youth Mass with refreshments.', $publication->description);
        self::assertSame(7, $publication->details->venueId);
        self::assertSame(3, $publication->details->parishId);
        self::assertTrue($publication->details->featured);
        self::assertSame(['name' => 'Fr Joe', 'email' => 'joe@example.test', 'phone' => '021 555 0100'], $publication->details->contact);
        self::assertSame('2026-10-12T18:00', $publication->details->startLocal);
        self::assertSame('2026-10-12T19:00', $publication->details->endLocal);
        self::assertSame('FREQ=WEEKLY;BYDAY=SU', $publication->details->rrule);
        self::assertNull($publication->eventType, 'A cancellation never reassigns the event type.');
    }

    public function testAPostponementMovesOnlyTheWhen(): void
    {
        $publication = $this->publish($this->row('postponement', [
            'title' => 'Youth Mass postponed',
            'description' => 'Bulletin snippet.',
            'event_date' => '2026-10-19',
            'event_time' => '18:30',
            'event_end_date' => '2026-10-19',
            'event_end_time' => '19:30',
            'venue_id' => 99,
        ], ['rrule' => 'FREQ=DAILY']));

        self::assertSame('postponed', $publication->details->statusFlag);
        self::assertSame('2026-10-19T18:30', $publication->details->startLocal);
        self::assertSame('2026-10-19T19:30', $publication->details->endLocal);
        self::assertSame('Youth Mass', $publication->title);
        self::assertSame('Weekly youth Mass with refreshments.', $publication->description);
        self::assertSame(7, $publication->details->venueId, 'A postponement does not change the venue.');
        self::assertSame('FREQ=WEEKLY;BYDAY=SU', $publication->details->rrule, 'Nor the recurrence.');
        self::assertSame('joe@example.test', $publication->details->contact['email']);
    }

    public function testAnUpdateOverlaysOnlyWhatItStates(): void
    {
        $publication = $this->publish($this->row('update', [
            'title' => 'Youth Mass',
            'description' => '',
            'event_date' => '2026-10-12',
            'event_time' => '19:00',
            'event_end_time' => '20:00',
            'contact' => 'Ring the office on 021 555 0100',
        ]));

        self::assertSame('scheduled', $publication->details->statusFlag);
        self::assertSame('2026-10-12T19:00', $publication->details->startLocal);
        self::assertSame('2026-10-12T20:00', $publication->details->endLocal);
        self::assertSame(7, $publication->details->venueId, 'The venue was not restated.');
        self::assertTrue($publication->details->featured);
        self::assertSame('Weekly youth Mass with refreshments.', $publication->description, 'An empty description keeps the live one.');
        self::assertSame('joe@example.test', $publication->details->contact['email'], 'A free-text contact line is not a contact record.');
        self::assertSame('FREQ=WEEKLY;BYDAY=SU', $publication->details->rrule);
    }

    public function testAnUpdateThatStatesTheVenueAndDescriptionReplacesThem(): void
    {
        $publication = $this->publish($this->row('update', [
            'title' => 'Youth Mass',
            'description' => 'Now with a talk after Mass.',
            'venue_id' => 12,
            'event_date' => '2026-10-12',
            'event_time' => '18:00',
        ]));

        self::assertSame(12, $publication->details->venueId);
        self::assertSame('Now with a talk after Mass.', $publication->description);
    }

    public function testAPortalChangeStillReplacesTheWholeEventBecauseItAlreadyStartedFromTheLiveOne(): void
    {
        $row = $this->row('update', [
            'title' => 'Youth Mass', 'description' => 'Portal text.', 'event_date' => '2026-10-12', 'event_time' => '18:00',
        ]);
        $row['source'] = 'portal';

        $publication = $this->publish($row);

        self::assertNull($publication->details->venueId, 'A portal form that cleared the venue means it.');
        self::assertSame('Portal text.', $publication->description);
    }

    public function testNothingIsOverlaidWithoutALiveEvent(): void
    {
        $row = $this->row('update', ['title' => 'Youth Mass', 'event_date' => '2026-10-12', 'event_time' => '18:00']);
        $store = new LiveOverlayStore($row, null);
        (new CandidatePublisher($store, new EventValidator(new DateTimeZone('Africa/Johannesburg'))))->publish(7);

        self::assertNull($store->publication->details->venueId);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     * @return array<string, mixed>
     */
    private function row(string $kind, array $fields, array $recurrence = []): array
    {
        return [
            'id' => '7',
            'status' => 'awaiting_approval',
            'approved_via' => 'reviewer',
            'approved_by' => 'reviewer@example.test',
            'approved_at' => '2026-09-25 09:00:00',
            'match_kind' => $kind,
            'match_event_id' => '34',
            'parish_id' => '3',
            'source' => 'email',
            'fields' => json_encode($fields, JSON_THROW_ON_ERROR),
            'recurrence' => $recurrence === [] ? null : json_encode($recurrence, JSON_THROW_ON_ERROR),
        ];
    }

    /** @param array<string, mixed> $row */
    private function publish(array $row): Publication
    {
        $store = new LiveOverlayStore($row, [
            'title' => 'Youth Mass',
            'content' => 'Weekly youth Mass with refreshments.',
            'excerpt' => '',
            'status' => 'publish',
            'event_type_term_ids' => [42],
            'featured_image_id' => 0,
            'meta' => [
                'parish_id' => '3',
                'venue_id' => '7',
                'start_local' => '2026-10-12T18:00',
                'end_local' => '2026-10-12T19:00',
                'all_day' => '',
                'rrule' => 'FREQ=WEEKLY;BYDAY=SU',
                'exdates' => [],
                'rdates' => [],
                'featured' => '1',
                'status_flag' => 'scheduled',
                'source_candidate_id' => '5',
                'contact' => ['name' => 'Fr Joe', 'email' => 'joe@example.test', 'phone' => '021 555 0100'],
            ],
        ]);
        (new CandidatePublisher($store, new EventValidator(new DateTimeZone('Africa/Johannesburg'))))->publish(7);

        return $store->publication;
    }
}

/** Calls the policy the way PublicationStore does: once to learn the target, again with the locked live snapshot. */
final class LiveOverlayStore extends PublicationStore
{
    public ?Publication $publication = null;

    /** @param array<string, mixed>|null $live */
    public function __construct(private array $row, private ?array $live)
    {
    }

    public function publish(int $candidateId, callable $prepare): int
    {
        $first = $prepare($this->row);
        $this->publication = $this->live !== null && $first->eventId !== null ? $prepare($this->row, $this->live) : $first;

        return $this->publication->eventId ?? 34;
    }
}
