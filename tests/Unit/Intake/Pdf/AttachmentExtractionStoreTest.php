<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake\Pdf;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Intake\Pdf\AttachmentExtractionStore;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AttachmentExtractionStoreTest extends TestCase
{
    public function testTheTextOfPdfsAlreadyReadIsReturnedForARetry(): void
    {
        $texts = $this->store([
            ['id' => 4, 'filename' => 'Fete.pdf', 'extracted_text' => 'Parish Fete, Saturday 12 May'],
            ['id' => 5, 'filename' => 'Empty.pdf', 'extracted_text' => ''],
        ])->findExtractedTextForMessage(7);

        self::assertSame([['filename' => 'Fete.pdf', 'text' => 'Parish Fete, Saturday 12 May']], $texts);
    }

    public function testAnImpossibleMessageIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store([])->findExtractedTextForMessage(0);
    }

    /** @param list<array<string, mixed>> $rows */
    private function store(array $rows): AttachmentExtractionStore
    {
        $repository = new class ($rows) extends AttachmentRepository {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            public function findExtractedTextByMessageIdAndMimeTypes(int $messageId, array $mimeTypes): array
            {
                return $mimeTypes === ['application/pdf'] ? $this->rows : [];
            }
        };

        return new AttachmentExtractionStore(
            $repository,
            new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-10-03T22:05:00');
                }
            }
        );
    }
}
