<?php

declare(strict_types=1);

namespace App\Playlist\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A playlist another context created through the playlist creation port, with the songs it holds. */
final readonly class CreatedPlaylist
{
    /**
     * @param list<Uuid> $songIds the songs the playlist holds, in its order
     */
    public function __construct(
        public PublicId $publicId,
        public array $songIds,
    ) {
    }
}
