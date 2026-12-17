<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\DTO\StaleAlbumPlays;

interface AlbumPlaysViewPortInterface
{
    /**
     * Names the albums of a member's summed plays in the shape of a recent item, in the order given.
     * An album outside the viewer's current library access is left out. The item's public ID is the
     * album's.
     *
     * @param list<StaleAlbumPlays> $plays
     * @return list<array<string, mixed>>
     */
    public function enrichAlbumPlays(array $plays, string $baseUrl): array;
}
