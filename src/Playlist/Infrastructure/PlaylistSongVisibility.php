<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure;

use App\Catalog\Application\Port\SongLookupInterface;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final class PlaylistSongVisibility implements PlaylistSongVisibilityInterface
{
    public function __construct(
        private readonly SongLookupInterface $songs,
    ) {
    }

    public function findVisibleSongId(PublicId $songId, LibraryReadScope $scope): ?Uuid
    {
        return $this->songs->findVisibleSongId($songId, $scope);
    }

    public function isVisible(Uuid $songId, LibraryReadScope $scope): bool
    {
        return $this->songs->visibleSongIds([$songId], $scope) !== [];
    }

    public function visibleSongs(array $songIds, LibraryReadScope $scope): array
    {
        if ($songIds === []) {
            return [];
        }

        $visible = array_map(static fn (Uuid $songId): string => $songId->toString(), $this->songs->visibleSongIds($songIds, $scope))
            |> array_flip(...);
        $songs = [];
        foreach ($songIds as $songId) {
            $key = $songId->toString();
            if (isset($visible[$key])) {
                $songs[$key] ??= $songId;
            }
        }

        return array_values($songs);
    }
}
