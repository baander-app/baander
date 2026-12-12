<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * @phpstan-type ViewingRow array{titleKind:'movie'|'episode',titleId:string,videoId:string,title:string,posterUrl:?string,seriesTitle:?string,seasonNumber:?int,episodeNumber:?int,positionSeconds:float,lastPlayedAt:?string,expiresAt:?string}
 * @phpstan-type ViewingPage array{items:list<ViewingRow>,nextOffset:?int,expiresAt:?string}
 * @phpstan-type Successor array{sourceEpisodeId:string,sourceVideoId:string,fileHash:string,sourceDurationSeconds:?float,fileEndSourceEpisodeId:string,fileEndSuccessor:?ViewingRow,creditsStartSeconds:?float,successor:?ViewingRow,successorStartSeconds:?float}
 * @phpstan-type FollowingEpisode array{episodeId:PublicId,videoId:PublicId,videoUuid:Uuid,title:string,seriesTitle:?string,artwork:?string}
 */
interface MemberViewingReadInterface
{
    /**
     * @return ViewingPage
     * @phpstan-impure
     */
    public function continueWatching(Uuid $memberId, LibraryReadScope $scope, ?string $kind = null, int $offset = 0, int $limit = 20): array;

    /**
     * @return ViewingPage
     * @phpstan-impure
     */
    public function upNext(Uuid $memberId, LibraryReadScope $scope, int $offset = 0, int $limit = 20): array;

    /**
     * @return Successor|null
     * @phpstan-impure
     */
    public function successor(Uuid $memberId, PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array;

    /**
     * The series' episodes after the episode, in the order `successor` walks them, that the scope
     * can see with an available file, whether or not anyone has watched them; at most $limit. Each
     * plays its first available file, and an episode that the file before it also plays, starting
     * with the named video, is left out. The artwork is the episode's still, else the series' poster.
     *
     * @return list<FollowingEpisode>
     * @phpstan-impure
     */
    public function followingEpisodes(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope, int $limit): array;
}
