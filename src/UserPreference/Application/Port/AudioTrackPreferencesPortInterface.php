<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\DTO\AudioSelectionView;

interface AudioTrackPreferencesPortInterface
{
    public function read(Uuid $userId, ?PublicId $episodeId, PublicId $videoId): AudioSelectionView;

    /**
     * The caller supplies an already-authorized series and inventory.
     * @param list<array{key:string,language:string,channels:int,isCommentary:bool,isDefault:bool,title:?string}> $tracks
     */
    public function resolve(Uuid $userId, ?Uuid $seriesId, array $tracks): AudioSelectionView;

    public function save(Uuid $userId, PublicId $episodeId, PublicId $videoId, string $trackKey, int $expectedVersion): AudioSelectionView;

    public function reset(Uuid $userId, PublicId $episodeId, PublicId $videoId, int $expectedVersion): AudioSelectionView;
}
