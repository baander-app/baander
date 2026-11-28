<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * @phpstan-type ResumeHistory array{videoId:string,placementId:string,episodeId:?string,movieId:?string,positionSeconds:float,lastPlayedAt:string}
 * @phpstan-type SeriesHistory array{seriesId:string,lastPlayedAt:string,completedEpisodeId:?string,completedAt:?string}
 */
interface ViewingHistoryReadInterface
{
    public const int MAX_RESUME_BATCH_SIZE = 1000;

    public const string UP_NEXT_EXPIRY_DAYS = 'activity.up_next_expiry_days';

    /** @return list<ResumeHistory> */
    public function resumes(Uuid $memberId, int $offset, int $limit, ?string $kind = null): array;

    /** @return list<SeriesHistory> */
    public function series(Uuid $memberId, int $offset, int $limit, ?\DateTimeImmutable $activeSince = null): array;

}
