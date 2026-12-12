<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Catalog;

use App\Catalog\Application\Port\SongLookupInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\Uuid;

/**
 * Reads lengths through the catalogue's contracts without a library scope: the party admitted
 * the item to its queue, so its members may play it whichever library holds it.
 */
final readonly class CatalogPartyMediaDurations implements PartyMediaDurationPortInterface
{
    public function __construct(
        private VideoPortInterface $videos,
        private SongLookupInterface $songs,
    ) {
    }

    public function duration(MediaKind $kind, Uuid $mediaId): ?float
    {
        $seconds = match ($kind) {
            MediaKind::Video => $this->videos->findByUuid($mediaId)?->getDuration(),
            MediaKind::Song => ($this->songs->findLyricSignatures([$mediaId])[$mediaId->toString()] ?? null)?->duration,
        };

        return $seconds === null || $seconds <= 0 ? null : (float) $seconds;
    }
}
