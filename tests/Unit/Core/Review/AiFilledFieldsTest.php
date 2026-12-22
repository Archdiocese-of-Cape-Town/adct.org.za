<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Core\Review;

use ADCT\ParishIntake\Core\Review\AiFilledFields;
use PHPUnit\Framework\TestCase;

final class AiFilledFieldsTest extends TestCase
{
    public function testOnlyListedFieldsThatStillHoldAValueCount(): void
    {
        $fields = [
            'title' => 'Sample event', 'event_date' => '2026-12-20', 'event_time' => '', 'description' => 'Text',
            'ai_fields_filled' => ['description', 'event_time', 'title', 'publish_status', 7],
        ];

        self::assertSame(['title', 'description'], AiFilledFields::of($fields));
        self::assertSame(['title'], AiFilledFields::keyFields($fields));
    }

    public function testAMissingOrMalformedListMeansNothingWasFilledByAi(): void
    {
        self::assertSame([], AiFilledFields::of(['title' => 'Sample']));
        self::assertSame([], AiFilledFields::of(['title' => 'Sample', 'ai_fields_filled' => false]));
        self::assertSame([], AiFilledFields::keyFields(['description' => 'x', 'ai_fields_filled' => ['description']]));
        self::assertNull(AiFilledFields::sentence(['ai_fields_filled' => 'title']));
    }

    public function testTheSentenceNamesEachAiFieldForTheApprover(): void
    {
        self::assertSame(
            'Filled in by AI, not read by the parser: Date, Venue. Check them against the original message before approving.',
            AiFilledFields::sentence(['event_date' => '2026-12-20', 'venue' => 'Hall', 'ai_fields_filled' => ['venue', 'event_date']])
        );
        self::assertStringContainsString('Title. Check it against', (string) AiFilledFields::sentence(['title' => 'T', 'ai_fields_filled' => ['title']]));
    }

    public function testWithoutDropsChangedFieldsAndAVenueChoiceReplacesTheAiVenue(): void
    {
        $fields = ['title' => 'T', 'venue' => 'Hall', 'ai_fields_filled' => ['title', 'venue']];

        self::assertSame(['venue'], AiFilledFields::without($fields, ['title'])['ai_fields_filled']);
        self::assertArrayNotHasKey('ai_fields_filled', AiFilledFields::without($fields, ['title', 'venue_id']));
        self::assertSame($fields, AiFilledFields::without($fields, ['description']));
        self::assertSame(['title' => 'T'], AiFilledFields::without(['title' => 'T'], ['title']));
    }
}
