<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Intake;

use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Ocr\OcrExtractionResult;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use PHPUnit\Framework\TestCase;

final class AttachmentRepositoryTest extends TestCase
{
    public function testUnreadablePdfsCoverEveryStatusThatLeavesAnOperatorWorkToDo(): void
    {
        $database = new RecordingAttachmentDatabase();
        $database->results = [
            ['filename' => 'October-poster.pdf', 'status' => 'no_text_layer', 'updated_at' => '2026-09-20 06:00:00'],
        ];

        $rows = (new AttachmentRepository($database))->findRecentUnreadablePdfs(5);

        $arguments = $database->preparedArguments[0]['arguments'] ?? [];
        self::assertSame(PdfExtractionResult::MIME_TYPE, $arguments[0] ?? null);
        self::assertSame([
            PdfExtractionResult::STATUS_NO_TEXT_LAYER,
            PdfExtractionResult::STATUS_SKIPPED_SIZE,
            PdfExtractionResult::STATUS_SKIPPED_PAGE_LIMIT,
            PdfExtractionResult::STATUS_SKIPPED_TIMEOUT,
            PdfExtractionResult::STATUS_FAILED,
        ], array_slice($arguments, 1, 5));
        self::assertNotContains(
            PdfExtractionResult::STATUS_EXTRACTED,
            $arguments,
            'A PDF that produced text is not operator work.'
        );
        self::assertNotContains(
            AttachmentStoragePolicy::STATUS_SKIPPED_TYPE,
            $arguments,
            'A PDF that is not really a PDF is reported by the storage policy, not here.'
        );
        self::assertSame('October-poster.pdf', $rows[0]['filename'] ?? null);
    }

    public function testTheLimitIsBoundedSoTheAdminScreenCannotBeFlooded(): void
    {
        $database = new RecordingAttachmentDatabase();

        (new AttachmentRepository($database))->findRecentUnreadablePdfs(5_000);

        self::assertStringEndsWith('LIMIT %d', $database->preparedArguments[0]['query'] ?? '');
        self::assertSame(50, $database->preparedArguments[0]['arguments'][6] ?? null);
    }

    public function testAMissingLimitStillAsksForOneRow(): void
    {
        $database = new RecordingAttachmentDatabase();

        (new AttachmentRepository($database))->findRecentUnreadablePdfs(0);

        self::assertSame(1, $database->preparedArguments[0]['arguments'][6] ?? null);
    }

    /**
     * #181 regression: the query declared six status placeholders for five
     * status arguments. Every test in this file still passed, because the
     * double recorded the call without ever checking the counts -- which is
     * exactly what real wpdb::prepare() refuses to do.
     */
    public function testEveryPlaceholderHasExactlyOneArgument(): void
    {
        $database = new RecordingAttachmentDatabase();

        try {
            (new AttachmentRepository($database))->findRecentUnreadablePdfs(5);
        } catch (\Throwable $thrown) {
            self::fail('prepare() was given a mismatched query: ' . $thrown->getMessage());
        }

        $prepared = $database->preparedArguments[0] ?? null;
        self::assertNotNull($prepared);
        self::assertSame(
            substr_count((string) $prepared['query'], '%s') + substr_count((string) $prepared['query'], '%d'),
            count($prepared['arguments']),
            'wpdb::prepare() refuses to parameterise a query whose placeholder count '
            . 'does not match its argument count, and returns it unprepared.'
        );
    }

        public function testUnreadableImagesCoverEveryStatusThatLeavesAnOperatorWorkToDo(): void
        {
            $database = new RecordingAttachmentDatabase();
            $database->results = [
                ['filename' => 'parish-retreat.jpg', 'status' => 'no_text', 'updated_at' => '2026-09-20 06:00:00'],
            ];

            $rows = (new AttachmentRepository($database))->findRecentUnreadableImages(5);

            $arguments = $database->preparedArguments[0]['arguments'] ?? [];
            self::assertSame(['image/jpeg', 'image/png', 'image/webp'], array_slice($arguments, 0, 3));
            self::assertSame([
                OcrExtractionResult::STATUS_NO_TEXT,
                OcrExtractionResult::STATUS_SKIPPED_SIZE,
                OcrExtractionResult::STATUS_SKIPPED_TIMEOUT,
                OcrExtractionResult::STATUS_SKIPPED_RATE_LIMIT,
                OcrExtractionResult::STATUS_NOT_CONFIGURED,
                OcrExtractionResult::STATUS_FAILED,
            ], array_slice($arguments, 3, 6));
            self::assertNotContains(
                OcrExtractionResult::STATUS_EXTRACTED,
                $arguments,
                'An image that produced text is not operator work.'
            );
            self::assertStringEndsWith('LIMIT %d', $database->preparedArguments[0]['query'] ?? '');
            self::assertSame(5, $database->preparedArguments[0]['arguments'][9] ?? null);
            self::assertSame('parish-retreat.jpg', $rows[0]['filename'] ?? null);
        }

        public function testRecentImagesLeaveOutLikelyLogosBeforeTheLimitApplies(): void
        {
            $database = new RecordingAttachmentDatabase();

            (new AttachmentRepository($database))->findRecentImages(5);

            ['query' => $query, 'arguments' => $arguments] = $database->preparedArguments[0];
            self::assertStringEndsWith('AND status <> %s ORDER BY id DESC LIMIT %d', $query);
            self::assertSame([AttachmentStoragePolicy::STATUS_LIKELY_LOGO, 5], array_slice($arguments, -2));
            self::assertSame(substr_count($query, '%s') + substr_count($query, '%d'), count($arguments));
        }

        public function testTheUnreadableImageLimitIsBoundedToo(): void
        {
            $database = new RecordingAttachmentDatabase();

            (new AttachmentRepository($database))->findRecentUnreadableImages(5_000);

            self::assertSame(50, $database->preparedArguments[0]['arguments'][9] ?? null);
        }

        public function testAMissingUnreadableImageLimitStillAsksForOneRow(): void
        {
            $database = new RecordingAttachmentDatabase();

            (new AttachmentRepository($database))->findRecentUnreadableImages(0);

            self::assertSame(1, $database->preparedArguments[0]['arguments'][9] ?? null);
        }

        public function testPendingImagesAreLimitedToOnesThatHaveNotBeenTried(): void
        {
            $database = new RecordingAttachmentDatabase();

            $rows = (new AttachmentRepository($database))->findPendingImagesForMessage(7);

            $query = $database->preparedArguments[0]['query'] ?? '';
            $arguments = $database->preparedArguments[0]['arguments'] ?? [];

            self::assertSame(7, $arguments[0] ?? null);
            self::assertSame(['image/jpeg', 'image/png', 'image/webp'], array_slice($arguments, 1, 3));
            self::assertSame(OcrExtractionResult::METHOD_NONE, $arguments[4] ?? null);
            self::assertSame('pending', $arguments[5] ?? null);
            self::assertStringContainsString('extraction_method = %s', $query);
            self::assertStringContainsString('status = %s', $query);
            self::assertStringContainsString("storage_path <> %s", $query);
            self::assertSame(
                substr_count($query, '%s') + substr_count($query, '%d'),
                count($arguments),
                'every placeholder needs exactly one argument'
            );
            self::assertSame([], $rows);
        }

        public function testExtractedTextIsReadBackOnlyForRowsThatWereExtracted(): void
        {
            $database = new RecordingAttachmentDatabase();
            $database->results = [['id' => 4, 'filename' => 'Fete.pdf', 'extracted_text' => 'Parish Fete']];

            $rows = (new AttachmentRepository($database))->findExtractedTextByMessageIdAndMimeTypes(7, [PdfExtractionResult::MIME_TYPE]);

            $query = $database->preparedArguments[0]['query'] ?? '';
            $arguments = $database->preparedArguments[0]['arguments'] ?? [];

            self::assertSame([7, PdfExtractionResult::STATUS_EXTRACTED, PdfExtractionResult::MIME_TYPE, ''], $arguments);
            self::assertStringContainsString('extracted_text IS NOT NULL', $query);
            self::assertStringContainsString('ORDER BY id ASC', $query);
            self::assertSame(substr_count($query, '%s') + substr_count($query, '%d'), count($arguments));
            self::assertSame('Parish Fete', $rows[0]['extracted_text'] ?? null);
        }

        public function testExtractedTextRejectsAnImpossibleMessageIdAndAsksNothingForNoTypes(): void
        {
            $database = new RecordingAttachmentDatabase();
            $repository = new AttachmentRepository($database);

            self::assertSame([], $repository->findExtractedTextByMessageIdAndMimeTypes(7, []));
            self::assertSame([], $database->preparedArguments);

            $this->expectException(\InvalidArgumentException::class);
            $repository->findExtractedTextByMessageIdAndMimeTypes(0, [PdfExtractionResult::MIME_TYPE]);
        }

        public function testPendingImagesRejectAnImpossibleMessageId(): void
        {
            $this->expectException(\InvalidArgumentException::class);

            (new AttachmentRepository(new RecordingAttachmentDatabase()))->findPendingImagesForMessage(0);
        }

        public function testThePendingImageQueryIsSafeOnBothMySqlAndMariaDb(): void
        {
            $database = new RecordingAttachmentDatabase();

            (new AttachmentRepository($database))->findPendingImagesForMessage(3);

            $query = (string) ($database->preparedArguments[0]['query'] ?? '');

            foreach (['REGEXP', 'JSON_', '->>', 'GROUP_CONCAT', 'ON DUPLICATE', 'WINDOW '] as $unsupported) {
                self::assertStringNotContainsString(
                    $unsupported,
                    $query,
                    sprintf('%s is not portable across MySQL 8 and MariaDB 10.11', $unsupported)
                );
            }

            self::assertStringEndsWith('ORDER BY id ASC', $query);
        }

                /**
                 * #172: the review queue offers a promote control per attachment, so it
                 * needs to know which of a message's attachments are eligible. Eligibility
                 * is the promotable set -- browser-readable images plus the bulletin PDF
                 * -- and NOT the storage allowlist. HEIC and HEIF are stored, so an
                 * operator can open them, but no browser renders them, so promoting one
                 * would publish a link that is broken for every visitor who clicks it.
                 *
                 * The query names each type literally rather than matching a LIKE on
                 * `image/%`, precisely so that adding a storable-but-unrenderable type to
                 * AttachmentStoragePolicy cannot silently widen what can be published.
                 */
                public function testPromotableAttachmentsCoverTheBrowserReadableTypesAndTheBulletin(): void
                {
                    $database = new RecordingAttachmentDatabase();
                    $database->results = [
                        ['id' => 5, 'message_id' => 7, 'filename' => 'october.pdf', 'mime_type' => 'application/pdf',
                            'size_bytes' => 120, 'storage_path' => 'inbound/a.pdf', 'status' => 'stored'],
                    ];

                    $rows = (new AttachmentRepository($database))->findPromotableForMessage(7);

                    $query = (string) ($database->preparedArguments[0]['query'] ?? '');
                    $arguments = $database->preparedArguments[0]['arguments'] ?? [];

                    self::assertSame(7, $arguments[0] ?? null);
                    self::assertSame(
                        ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', ''],
                        array_slice($arguments, 1, 5),
                        'only the four browser-readable types, then the empty-storage-path guard'
                    );
                    foreach (['image/heic', 'image/heif', 'image/%', 'image/*'] as $notPromotable) {
                        self::assertNotContains(
                            $notPromotable,
                            $arguments,
                            'a storable but unrenderable type must not be promotable'
                        );
                    }
                    self::assertStringContainsString('storage_path IS NOT NULL', $query);
                    self::assertStringContainsString('storage_path <> %s', $query);
                    self::assertStringEndsWith('ORDER BY id ASC', $query);
                    self::assertSame(
                        substr_count($query, '%s') + substr_count($query, '%d'),
                        count($arguments),
                        'every placeholder needs exactly one argument'
                    );
                    self::assertSame('october.pdf', $rows[0]['filename'] ?? null);
                }

                public function testPromotableAttachmentsAskForTheFieldsAReviewerNeeds(): void
                {
                    $database = new RecordingAttachmentDatabase();

                    (new AttachmentRepository($database))->findPromotableForMessage(3);

                    $query = (string) ($database->preparedArguments[0]['query'] ?? '');
                    foreach ([
                        'id', 'message_id', 'filename', 'mime_type', 'size_bytes', 'storage_path', 'status',
                    ] as $column) {
                        self::assertMatchesRegularExpression(
                            '/\b' . $column . '\b/',
                            $query,
                            sprintf('the promote control needs %s', $column)
                        );
                    }
                    self::assertStringNotContainsString('extracted_text', $query);
                    self::assertStringNotContainsString('content_hash', $query);
                }

                public function testPromotableAttachmentsRejectAnImpossibleMessageId(): void
                {
                    $this->expectException(\InvalidArgumentException::class);

                    (new AttachmentRepository(new RecordingAttachmentDatabase()))->findPromotableForMessage(0);
                }

                public function testThePromotableQueryIsSafeOnBothMySqlAndMariaDb(): void
                {
                    $database = new RecordingAttachmentDatabase();

                    (new AttachmentRepository($database))->findPromotableForMessage(3);

                    $query = (string) ($database->preparedArguments[0]['query'] ?? '');

                    foreach (['REGEXP', 'JSON_', '->>', 'GROUP_CONCAT', 'ON DUPLICATE', 'WINDOW '] as $unsupported) {
                        self::assertStringNotContainsString(
                            $unsupported,
                            $query,
                            sprintf('%s is not portable across MySQL 8 and MariaDB 10.11', $unsupported)
                        );
                    }
                }
            }

final class RecordingAttachmentDatabase extends DatabaseConnection
{
    /**
     * @var list<string>
     */
    public array $queries = [];

    /**
     * @var list<array{query: string, arguments: array<int, mixed>}>
     */
    public array $preparedArguments = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $results = [];

    private string $error = '';

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        $this->preparedArguments[] = ['query' => $query, 'arguments' => $arguments];

        $expected = substr_count($query, '%s') + substr_count($query, '%d');

        if ($expected !== count($arguments)) {
            throw new \InvalidArgumentException(sprintf(
                'wpdb::prepare() was called incorrectly: %d placeholders for %d arguments',
                $expected,
                count($arguments)
            ));
        }

        return $query;
    }

    public function query(string $query): int|false
    {
        $this->queries[] = $query;

        return 1;
    }

    public function getRow(string $query): ?array
    {
        return $this->results[0] ?? null;
    }

    public function getResults(string $query): array
    {
        $this->queries[] = $query;

        return $this->results;
    }

    public function escapeLike(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function insertId(): int
    {
        return 1;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
        $this->error = '';
    }

    public function lastError(): string
    {
        return $this->error;
    }
}
