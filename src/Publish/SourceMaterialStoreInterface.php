<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Publish;

use DomainException;

/**
 * An event's promoted source material (#172, ADR 0025). No publish method on purpose: publishing an event
 * never makes its bulletin public. Each mutation writes its own audit row. File I/O, so never call it
 * inside a database transaction; a failed promotion leaves the event published without the material.
 */
interface SourceMaterialStoreInterface
{
    /** @throws DomainException when the copy cannot be made */
    public function promote(int $eventId, int $attachmentId, string $role): SourceAttachment;

    /** A visibility change: the media library copy stays and the poster role releases the featured image. */
    public function remove(int $eventId, int $mediaId): void;

    /**
     * The event's material in publisher order: the only way the front end learns what an event has.
     *
     * @return list<SourceAttachment>
     */
    public function forEvent(int $eventId): array;
}
