<?php

declare(strict_types=1);

namespace App\Playlist\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class DeletePlaylistCommand
{
    public function __construct(
        public PublicId $playlistId,
        public Uuid $actorUuid,
    ) {
    }
}
