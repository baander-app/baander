<?php

declare(strict_types=1);

namespace App\Playlist\Domain\ReadModel;

use App\Shared\Domain\Model\PublicId;

/** An account that a playlist is shared with. */
final readonly class PlaylistCollaborator
{
    public function __construct(
        public PublicId $publicId,
        public string $name,
    ) {
    }
}
