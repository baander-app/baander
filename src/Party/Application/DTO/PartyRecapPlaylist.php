<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;

/** The playlist a recap was saved as, and which of the recap's items it took. */
final readonly class PartyRecapPlaylist
{
    /**
     * @param list<PublicId> $saved       the recap items whose songs the playlist holds, in recap order
     * @param list<PublicId> $unavailable the recap items it left out: songs the saver cannot see on their own, or that are gone
     */
    public function __construct(
        public PublicId $playlistId,
        public array $saved,
        public array $unavailable,
    ) {
    }
}
