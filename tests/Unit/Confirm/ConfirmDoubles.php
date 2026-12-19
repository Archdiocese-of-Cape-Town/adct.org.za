<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Confirm;

use ADCT\ParishIntake\Confirm\ConfirmationBatch;
use ADCT\ParishIntake\Confirm\ConfirmationCandidate;
use ADCT\ParishIntake\Confirm\ConfirmationComposer;
use ADCT\ParishIntake\Confirm\ConfirmationReason;
use ADCT\ParishIntake\Confirm\ConfirmationRenderer;
use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use DateTimeImmutable;
use DateTimeZone;

/** Builders shared by the confirmation tests and the review screen's resend tests. */
final class ConfirmDoubles
{
    public const ZONE = 'Africa/Johannesburg';

    /** @param list<ConfirmationCandidate>|null $candidates */
    public static function batch(
        ?array $candidates = null,
        int $messageId = 901,
        ?string $senderEmail = 'sender@example.test',
        string $senderTrust = SenderTrust::UNKNOWN,
        ?string $replyToEmail = null,
        string $replyToTrust = SenderTrust::UNKNOWN,
        bool $automatedOrList = false,
        ?string $originalMessageId = '<original-901@example.test>',
        ?ConfirmationReason $emptyReason = null,
        bool $partial = false
    ): ConfirmationBatch {
        return new ConfirmationBatch(
            $messageId,
            4,
            $senderEmail,
            'Example Sender',
            'Event notice',
            new DateTimeImmutable('2026-10-01 12:00:00', new DateTimeZone(self::ZONE)),
            $replyToEmail,
            $senderTrust,
            $replyToTrust,
            $automatedOrList,
            $originalMessageId,
            $candidates ?? [self::candidate(101, 'Harvest lunch')],
            $emptyReason,
            $partial
        );
    }

    public static function candidate(int $id, string $title): ConfirmationCandidate
    {
        return new ConfirmationCandidate($id, [
            'title' => $title,
            'event_date' => '2026-10-12',
            'event_time' => '18:30',
            'venue' => 'St Example Hall',
            'parish_name' => 'St Example Parish',
            'description' => 'A parish gathering.',
        ], [], 0.91, []);
    }

    /** @return array{subject: string, html: string, text: string} */
    public static function render(ConfirmationCandidate ...$candidates): array
    {
        $links = [];
        foreach ($candidates as $candidate) {
            foreach (['approve', 'deny', 'edit'] as $action) {
                $links[$candidate->id][$action] = 'https://adct.example.test/action?token=' . $action;
            }
        }

        return (new ConfirmationRenderer())->render(
            self::batch(array_values($candidates), originalMessageId: null),
            $links,
            'https://adct.example.test/action?token=all'
        );
    }

    public static function composer(MemoryTokenStore $tokens, ?ClockInterface $clock = null): ConfirmationComposer
    {
        return new ConfirmationComposer(
            new ActionTokenService($tokens, $clock ?? self::clock('2026-10-12 09:15:00')),
            new ConfirmationRenderer(),
            static fn (string $token): string => 'https://adct.example.test/action?token=' . rawurlencode($token)
        );
    }

    public static function clock(string $time): ClockInterface
    {
        return new class (new DateTimeImmutable($time, new DateTimeZone(self::ZONE))) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current)
            {
            }

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };
    }
}
