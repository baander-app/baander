<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\DTO\SubtitleSelectionView;

interface SubtitlePreferencesPortInterface
{
    public function read(Uuid $userId, ?PublicId $episodeId, PublicId $videoId): SubtitleSelectionView;

    /**
     * The caller supplies an already-authorized series and inventory.
     * @param list<array{key:string,language:string,isForced:bool,isSdh:bool,isDefault:bool,title:?string}> $tracks
     */
    public function resolve(Uuid $userId, ?Uuid $seriesId, array $tracks): SubtitleSelectionView;

    /** A null track key remembers explicit Off. */
    public function save(Uuid $userId, PublicId $episodeId, PublicId $videoId, ?string $trackKey, int $expectedVersion): SubtitleSelectionView;

    public function reset(Uuid $userId, PublicId $episodeId, PublicId $videoId, int $expectedVersion): SubtitleSelectionView;
}
