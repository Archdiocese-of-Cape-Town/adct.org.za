<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Review\Portal;

require_once __DIR__ . '/PortalTestDoubles.php';

use ADCT\ParishIntake\Core\Ingestion\PreparedEmailAttachment;
use ADCT\ParishIntake\Infra\Storage\PrivateStorage;
use ADCT\ParishIntake\Review\Portal\PosterUpload;
use PHPUnit\Framework\TestCase;

/** ADR 0037: what counts as a poster is decided by the bytes, and only a real browser upload is read. */
final class PosterUploadTest extends TestCase
{
    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/adct-poster-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        rmdir($this->directory);
        unset($GLOBALS['adct_portal_uploads'], $GLOBALS['adct_portal_max_upload'], $GLOBALS['adct_portal_errors']);
        $_FILES = [];
    }

    public function testNoFileIsFineAndAPictureIsStoredPrivatelyUnderARandomName(): void
    {
        $posters = $this->posters();
        self::assertNull($posters->read());
        $_FILES = ['poster' => ['error' => UPLOAD_ERR_NO_FILE, 'name' => '', 'tmp_name' => '']];
        self::assertNull($posters->read());

        // The name and type the browser claims are not believed.
        $this->upload((string) base64_decode(self::PNG, true), '../../wp-config.php', 'application/x-php');
        $poster = $posters->read();
        self::assertInstanceOf(PreparedEmailAttachment::class, $poster);
        self::assertSame('image/png', $poster->mimeType);
        self::assertSame('wp-config.php', $poster->filename, 'Display text only.');

        $row = $posters->store($poster);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\.png\z/', $row['storage_path']);
        self::assertFileExists($this->directory . '/' . $row['storage_path']);
        $posters->discard($row);
        self::assertFileDoesNotExist($this->directory . '/' . $row['storage_path']);
    }

    public function testAnythingButAPictureIsRefused(): void
    {
        foreach (['%PDF-1.4 fixture', '<?php echo 1;', "\x89PNG\r\n\x1A\nnot really", ''] as $content) {
            $this->upload($content, 'poster.png', 'image/png');
            self::assertStringContainsString('must be a JPG, PNG or WebP picture', (string) $this->message());
        }
    }

    public function testALargeAnUnfinishedOrAForgedUploadIsRefused(): void
    {
        $GLOBALS['adct_portal_max_upload'] = 8 * 1024 * 1024;
        $_FILES = ['poster' => ['error' => UPLOAD_ERR_INI_SIZE, 'name' => 'a.png', 'tmp_name' => '']];
        self::assertStringContainsString('smaller than 8 MB', (string) $this->message());

        $GLOBALS['adct_portal_max_upload'] = 10;
        $this->upload((string) base64_decode(self::PNG, true));
        self::assertStringContainsString('too large', (string) $this->message());

        $_FILES['poster']['error'] = UPLOAD_ERR_PARTIAL;
        self::assertStringContainsString('did not arrive completely', (string) $this->message());

        $GLOBALS['adct_portal_uploads'] = [];
        $_FILES['poster']['error'] = UPLOAD_ERR_OK;
        self::assertStringContainsString('did not arrive completely', (string) $this->message(), 'A path that is not an upload is never read.');

        $_FILES = ['poster' => ['error' => [0], 'name' => ['a'], 'tmp_name' => ['b']]];
        self::assertStringContainsString('did not arrive completely', (string) $this->message());
    }

    private function message(): ?string
    {
        $result = $this->posters()->read();

        return is_string($result) ? $result : null;
    }

    private function posters(): PosterUpload
    {
        return new PosterUpload(new PrivateStorage($this->directory));
    }

    private function upload(string $content, string $name = 'poster.png', string $type = 'image/png'): void
    {
        $path = $this->directory . '/upload.tmp';
        file_put_contents($path, $content);
        $GLOBALS['adct_portal_uploads'] = [$path];
        $_FILES = ['poster' => ['error' => UPLOAD_ERR_OK, 'name' => $name, 'type' => $type, 'tmp_name' => $path, 'size' => strlen($content)]];
    }
}
