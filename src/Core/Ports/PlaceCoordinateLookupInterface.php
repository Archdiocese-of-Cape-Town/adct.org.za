<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ports;

use ADCT\ParishIntake\Core\Events\KnownPlace;

/** The parish and venue coordinates the suburb lookup reads; only places that carry a pin are returned. */
interface PlaceCoordinateLookupInterface
{
    /** @return list<KnownPlace> at most $limit named places with coordinates */
    public function placesWithCoordinates(int $limit): array;

    /** @return list<string> distinct suburb and area names for the filter's datalist */
    public function suburbNames(int $limit): array;
}
