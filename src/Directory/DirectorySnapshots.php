<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Directory;

use ADCT\ParishIntake\Core\Directory\DirectorySnapshot;
use ADCT\ParishIntake\Core\Ports\DirectorySnapshotProviderInterface;
use Closure;
use Throwable;

/**
 * The parser's directory: built once per directory version and kept in a transient keyed by that version, so
 * any write (which bumps the version) invalidates it. An unreadable cache entry is rebuilt, never fatal.
 */
final class DirectorySnapshots implements DirectorySnapshotProviderInterface
{
    public const TRANSIENT_PREFIX = 'adct_pi_directory_snapshot_v';
    private const TTL_SECONDS = 43200;

    private ?DirectorySnapshot $loaded = null;

    /** @param Closure(): DirectorySnapshot $load reads the live directory */
    public function __construct(private DirectoryVersion $version, private Closure $load)
    {
    }

    public static function fromRepositories(
        DirectoryVersion $version,
        ParishRepository $parishes,
        VenueRepository $venues,
        ParishContactRepository $contacts
    ): self {
        return new self($version, static fn (): DirectorySnapshot => new DirectorySnapshot(
            array_map(static fn (array $parish): array => [
                'id' => (int) ($parish['id'] ?? 0),
                'name' => (string) ($parish['name'] ?? ''),
                'slug' => (string) ($parish['slug'] ?? ''),
                'area' => (string) ($parish['area'] ?? ''),
                'church' => (string) ($parish['church'] ?? ''),
                'suburb' => (string) ($parish['suburb'] ?? ''),
                'aliases' => [],
                'status' => (string) ($parish['status'] ?? 'active'),
            ], $parishes->findAllForImport()),
            $venues->findActiveVenues(),
            $contacts->findAllForDirectory()
        ));
    }

    public function getSnapshot(): DirectorySnapshot
    {
        $version = $this->version->current();
        if ($this->loaded?->version === $version) {
            return $this->loaded;
        }

        $key = self::TRANSIENT_PREFIX . $version;
        $snapshot = $this->cached($key, $version);
        if ($snapshot === null) {
            $snapshot = ($this->load)()->withVersion($version);
            if (! set_transient($key, $snapshot->toArray(), self::TTL_SECONDS)
                && $this->cached($key, $version)?->toArray() !== $snapshot->toArray()) {
                error_log('[ADCT Parish Intake] The directory snapshot could not be cached; it is rebuilt per request.');
            }
        }

        return $this->loaded = $snapshot;
    }

    private function cached(string $key, int $version): ?DirectorySnapshot
    {
        $cached = get_transient($key);
        if (! is_array($cached)) {
            return null;
        }
        try {
            $snapshot = DirectorySnapshot::fromArray($cached);
        } catch (Throwable) {
            return null;
        }

        return $snapshot->version === $version ? $snapshot : null;
    }
}
