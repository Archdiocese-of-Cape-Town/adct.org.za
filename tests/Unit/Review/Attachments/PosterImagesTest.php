<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Attachments;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Intake\AttachmentRepository;
use ADCT\ParishIntake\Review\Attachments\PosterImages;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use PHPUnit\Framework\TestCase;

/** PosterImages is what stops an emailed token browsing the private store, so these are mostly refusals. */
final class PosterImagesTest extends TestCase
{
    private const STORAGE_A = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90.jpg';
    private const STORAGE_B = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0.png';

    public function testATokenReachesTheFirstReadableImageOfItsOwnCandidatesMessage(): void
    {
        $posters = $this->posters(
            [42 => [$this->row(10, 42, '../../wp-config.php'), $this->row(11, 42, self::STORAGE_A), $this->row(12, 42, self::STORAGE_B, 'image/png')],
                99 => [$this->row(21, 99, self::STORAGE_B, 'image/png')]],
            [5 => ['message_id' => '42'], 6 => ['message_id' => '99']]
        );

        self::assertSame(11, $posters->forBinding($this->binding(5))?->attachmentId);
        self::assertSame(21, $posters->forBinding($this->binding(6))?->attachmentId);
    }

    public function testOnlyAnEventCandidateBindingHasAPoster(): void
    {
        $posters = $this->posters([42 => [$this->row(11, 42, self::STORAGE_A)]], [5 => ['message_id' => 42]]);

        self::assertNull($posters->forBinding(new ActionTokenBinding(ActionTokenPurpose::APPROVE_EVENT, 'inbound_message', 5, 'p@example.test')));
    }

    public function testAManualOrPortalCandidateHasNoSourceMessageAndSoNoPoster(): void
    {
        $posters = $this->posters([42 => [$this->row(11, 42, self::STORAGE_A)]], [5 => ['message_id' => null], 7 => ['message_id' => '0']]);

        self::assertNull($posters->sourceMessageIdForCandidate(5));
        self::assertNull($posters->sourceMessageIdForCandidate(7));
        self::assertNull($posters->sourceMessageIdForCandidate(999));
        self::assertNull($posters->sourceMessageIdForCandidate(0));
        self::assertNull($posters->forBinding($this->binding(5)));
    }

    /** ADR 0037: a poster uploaded on My events names its candidate; only that candidate's own link reaches it. */
    public function testAPortalCandidatesUploadedPosterIsReachedThroughItsOwnTokenOnly(): void
    {
        $uploaded = ['candidate_id' => '5'] + $this->row(31, 0, self::STORAGE_A);
        $posters = $this->posters([5 => [$uploaded]], [5 => ['message_id' => null], 6 => ['message_id' => null]]);

        self::assertSame(31, $posters->forBinding($this->binding(5))?->attachmentId);
        self::assertTrue($posters->forCandidate(5)[0]->goesLiveWithItsEvent());
        self::assertNull($posters->forBinding($this->binding(6)));
        self::assertSame([], $posters->forCandidate(0));
        self::assertFalse($this->posters([42 => [$this->row(11, 42, self::STORAGE_A)]], [])->findById(11)?->goesLiveWithItsEvent(), 'An emailed poster needs its own decision.');
    }

    public function testAMessageWithNoReadableImageHasNoPoster(): void
    {
        $posters = $this->posters([42 => [$this->row(11, 42, self::STORAGE_A, 'image/png')]], [5 => ['message_id' => 42]]);

        self::assertSame([], $posters->forMessage(42));
        self::assertNull($posters->forBinding($this->binding(5)));
    }

    public function testALikelyLogoIsNeverOfferedAsThePoster(): void
    {
        $logo = $this->row(11, 42, self::STORAGE_A, 'image/jpeg', 'likely_logo');
        $candidates = [5 => ['message_id' => 42]];

        $posters = $this->posters([42 => [$logo, $this->row(12, 42, self::STORAGE_A)]], $candidates);
        self::assertSame(12, $posters->forBinding($this->binding(5))?->attachmentId);
        self::assertNull($this->posters([42 => [$logo]], $candidates)->forBinding($this->binding(5)));
    }

    public function testFindByIdOnlyReturnsAStoredBrowserReadableImage(): void
    {
        $posters = $this->posters([42 => [
            $this->row(11, 42, self::STORAGE_A),
            $this->row(12, 42, self::STORAGE_B, 'image/png', 'skipped_signature'),
            $this->row(13, 42, self::STORAGE_A, 'image/jpeg', 'stored', 15 * 1024 * 1024 + 1),
        ]], []);

        self::assertSame('image/jpeg', $posters->findById(11)?->mimeType);
        self::assertNull($posters->findById(12), 'a skipped row has no file');
        self::assertNull($posters->findById(13), 'larger than the storage cap');
        self::assertNull($posters->findById(14));
        self::assertNull($posters->findById(0));
    }

    public function testADatabaseFailureMeansNoImageRatherThanAnError(): void
    {
        $database = new PosterImagesDatabase([], []);
        $database->error = 'gone away';
        $posters = new PosterImages(new AttachmentRepository($database), new EventCandidateRepository($database));

        self::assertNull($posters->findById(11));
        self::assertSame([], $posters->forMessage(42));
    }

    /**
     * @param array<int, list<array<string, mixed>>> $attachmentsByMessage
     * @param array<int, array<string, mixed>> $candidates
     */
    private function posters(array $attachmentsByMessage, array $candidates): PosterImages
    {
        $database = new PosterImagesDatabase($attachmentsByMessage, $candidates);

        return new PosterImages(new AttachmentRepository($database), new EventCandidateRepository($database));
    }

    /** @return array<string, mixed> */
    private function row(int $id, int $messageId, string $storage, string $mime = 'image/jpeg', string $status = 'stored', int $size = 100): array
    {
        return ['id' => (string) $id, 'message_id' => (string) $messageId, 'filename' => 'poster', 'storage_path' => $storage,
            'mime_type' => $mime, 'size_bytes' => (string) $size, 'status' => $status];
    }

    private function binding(int $candidateId): ActionTokenBinding
    {
        return new ActionTokenBinding(ActionTokenPurpose::APPROVE_EVENT, 'event_candidate', $candidateId, 'parish@example.test');
    }
}

/** Answers the three reads PosterImages makes: an attachment by id, a message's images, a candidate by id. */
final class PosterImagesDatabase extends DatabaseConnection
{
    public string $error = '';

    /**
     * @param array<int, list<array<string, mixed>>> $attachmentsByMessage
     * @param array<int, array<string, mixed>> $candidates
     */
    public function __construct(private array $attachmentsByMessage, private array $candidates)
    {
    }

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return json_encode([$query, $arguments], JSON_THROW_ON_ERROR);
    }

    public function query(string $query): int|false
    {
        return false;
    }

    public function getRow(string $query): ?array
    {
        [$sql, $arguments] = json_decode($query, true, 512, JSON_THROW_ON_ERROR);

        return str_contains($sql, 'adct_pi_event_candidates') ? ($this->candidates[$arguments[0]] ?? null) : null;
    }

    public function getResults(string $query): array
    {
        if ($this->error !== '') {
            return [];
        }
        [$sql, $arguments] = json_decode($query, true, 512, JSON_THROW_ON_ERROR);
        if (str_contains($sql, 'WHERE id = %d')) {
            $all = array_merge([], ...array_values($this->attachmentsByMessage));

            return array_values(array_filter($all, static fn (array $row): bool => (int) $row['id'] === $arguments[0]));
        }

        return $this->attachmentsByMessage[$arguments[0]] ?? [];
    }

    public function escapeLike(string $text): string
    {
        return $text;
    }

    public function insertId(): int
    {
        return 0;
    }

    public function charsetCollate(): string
    {
        return '';
    }

    public function clearLastError(): void
    {
    }

    public function lastError(): string
    {
        return $this->error;
    }
}
