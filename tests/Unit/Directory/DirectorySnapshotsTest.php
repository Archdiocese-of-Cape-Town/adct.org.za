<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Directory;

use ADCT\ParishIntake\Core\Directory\DirectorySnapshot;
use ADCT\ParishIntake\Directory\DirectorySnapshots;
use ADCT\ParishIntake\Directory\DirectoryVersion;
use ADCT\ParishIntake\Infra\Database\DatabaseConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DirectorySnapshotsTest extends TestCase
{
    private int $loads = 0;

    protected function setUp(): void
    {
        $GLOBALS['adct_directory_transients'] = [];
        $GLOBALS['adct_directory_log'] = [];
        $GLOBALS['adct_directory_transient_writes_fail'] = false;
        $GLOBALS['adct_directory_options'] = [];
        $GLOBALS['adct_directory_cache_deletes'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['adct_directory_transients'],
            $GLOBALS['adct_directory_log'],
            $GLOBALS['adct_directory_transient_writes_fail'],
            $GLOBALS['adct_directory_options'],
            $GLOBALS['adct_directory_cache_deletes']
        );
    }

    public function testSnapshotIsCachedByVersionAndRebuiltAfterInvalidation(): void
    {
        $versions = new SnapshotTestVersion();
        $provider = $this->provider($versions);

        $first = $provider->getSnapshot();

        self::assertSame($first, $provider->getSnapshot());
        self::assertSame(1, $this->loads);
        self::assertSame(1, $first->version);

        self::assertSame($first->toArray(), $this->provider($versions)->getSnapshot()->toArray());
        self::assertSame(1, $this->loads, 'A second request reads the transient instead of the database.');

        $versions->bump();
        $second = $provider->getSnapshot();

        self::assertSame(2, $second->version);
        self::assertSame(2, $this->loads);
        self::assertArrayHasKey(DirectorySnapshots::TRANSIENT_PREFIX . '1', $GLOBALS['adct_directory_transients']);
        self::assertArrayHasKey(DirectorySnapshots::TRANSIENT_PREFIX . '2', $GLOBALS['adct_directory_transients']);
    }

    /**
     * The fix: an unreadable or mismatched cache entry used to throw, failing every intake run until the transient
     * expired. It is now a miss: the snapshot is rebuilt and the entry overwritten.
     */
    public function testACorruptOrMismatchedCacheEntryIsRebuiltInsteadOfThrown(): void
    {
        $key = DirectorySnapshots::TRANSIENT_PREFIX . '1';
        $mismatched = (new DirectorySnapshot([], [], []))->withVersion(7)->toArray();

        foreach (['not an array', ['version' => 'nonsense', 'parishes' => 'x'], $mismatched] as $corrupt) {
            $GLOBALS['adct_directory_transients'][$key] = $corrupt;
            $this->loads = 0;

            $snapshot = $this->provider(new SnapshotTestVersion())->getSnapshot();

            self::assertSame(1, $snapshot->version);
            self::assertSame(1, $this->loads);
            self::assertSame($snapshot->toArray(), $GLOBALS['adct_directory_transients'][$key]);
        }
    }

    /** The fix: a failed cache write used to throw; the snapshot is still served, rebuilt per request, and logged. */
    public function testAFailedCacheWriteStillServesTheSnapshotAndIsLogged(): void
    {
        $GLOBALS['adct_directory_transient_writes_fail'] = true;

        $snapshot = $this->provider(new SnapshotTestVersion())->getSnapshot();

        self::assertSame(1, $snapshot->version);
        self::assertStringContainsString('could not be cached', implode("\n", $GLOBALS['adct_directory_log']));
    }

    public function testTheVersionIsReadFromItsOptionAndAnInvalidValueIsRefused(): void
    {
        $version = new DirectoryVersion(new VersionDatabase());
        self::assertSame(0, $version->current());

        $GLOBALS['adct_directory_options'][DirectoryVersion::OPTION] = '41';
        self::assertSame(41, $version->current());

        $GLOBALS['adct_directory_options'][DirectoryVersion::OPTION] = '-1';
        $this->expectException(RuntimeException::class);
        $version->current();
    }

    public function testBumpIsOneAtomicUpsertThatClearsTheOptionCaches(): void
    {
        $database = new VersionDatabase();
        $GLOBALS['adct_directory_options'][DirectoryVersion::OPTION] = '3';

        self::assertSame(3, (new DirectoryVersion($database))->bump());
        self::assertCount(1, $database->queries);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1', $database->queries[0]);
        self::assertSame(['options:adct_pi_directory_version', 'options:alloptions', 'options:notoptions'], $GLOBALS['adct_directory_cache_deletes']);

        $database->result = false;
        $this->expectException(RuntimeException::class);
        (new DirectoryVersion($database))->bump();
    }

    private function provider(DirectoryVersion $versions): DirectorySnapshots
    {
        return new DirectorySnapshots($versions, function (): DirectorySnapshot {
            ++$this->loads;

            return new DirectorySnapshot([['id' => 1, 'name' => 'St Mary', 'status' => 'active']], [], []);
        });
    }
}

final class SnapshotTestVersion extends DirectoryVersion
{
    private int $version = 1;

    public function __construct()
    {
    }

    public function current(): int
    {
        return $this->version;
    }

    public function bump(): int
    {
        return ++$this->version;
    }
}

final class VersionDatabase extends DatabaseConnection
{
    /** @var list<string> */
    public array $queries = [];

    public int|false $result = 1;

    public function prefix(): string
    {
        return 'wp_';
    }

    public function prepare(string $query, mixed ...$arguments): string
    {
        return $query;
    }

    public function query(string $query): int|false
    {
        $this->queries[] = $query;

        return $this->result;
    }

    public function getRow(string $query): ?array
    {
        return null;
    }

    public function getResults(string $query): array
    {
        return [];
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
        return '';
    }
}
