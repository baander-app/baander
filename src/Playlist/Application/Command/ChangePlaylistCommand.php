<?php

declare(strict_types=1);

namespace App\Playlist\Application\Command;

use App\Playlist\Application\DTO\PlaylistChange;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class ChangePlaylistCommand
{
    /** @param LibraryReadScope $scope the actor's library read scope, which decides the songs that places count and additions may name */
    public function __construct(
        public PublicId $playlistId,
        public Uuid $actorUuid,
        public LibraryReadScope $scope,
        public PlaylistChange $change,
    ) {
    }
}
