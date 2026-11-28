<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface EpisodeTimelineReadInterface
{
    /**
     * @return array{episodePublicId:string,videoPublicId:string,fileHash:string,creditsStartMs:?int,episodeStartMs:?int,episodeEndMs:?int,ranges:list<array{episodePublicId:string,startMs:int,endMs:int}>}|null
     */
    public function forPlayback(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array;
}
