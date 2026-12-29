<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Domain\Model\OfflineDownload;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class DownloadEligibility
{
    public function __construct(
        private DownloadPermission $permission,
        private PlaybackMediaAccessInterface $access,
        private VideoPortInterface $videos,
    ) {
    }

    /** Null when the member may download the video. */
    public function refusal(Uuid $member, PublicId $video): ?DownloadRefusal
    {
        return $this->permission->refusal($member)
            ?? ($this->ownLibrariesHold($member, $video) ? null : DownloadRefusal::MediaUnavailable);
    }

    /** As refusal(), for a video by its ID; a video gone from the catalog is unavailable. */
    public function refusalForVideoId(Uuid $member, Uuid $video): ?DownloadRefusal
    {
        $publicId = $this->videos->findByUuid($video)?->getPublicId();

        return $publicId === null ? DownloadRefusal::MediaUnavailable : $this->refusal($member, $publicId);
    }

    /**
     * As refusalForVideoId() for an existing download; a download whose video was deleted is
     * unavailable to its owner.
     */
    public function refusalForDownload(OfflineDownload $download): ?DownloadRefusal
    {
        $video = $download->getVideoId();

        return $video === null
            ? DownloadRefusal::MediaUnavailable
            : $this->refusalForVideoId($download->getUserId(), $video);
    }

    /** The access check names no party, so a party's playback grant never admits a download. */
    private function ownLibrariesHold(Uuid $member, PublicId $video): bool
    {
        try {
            $this->access->assertVideoAccess($member, $video);
        } catch (PlaybackMediaUnavailable) {
            return false;
        }

        return true;
    }
}
