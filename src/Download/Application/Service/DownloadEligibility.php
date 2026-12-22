<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Auth\Application\Port\GuestAccountsInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\OfflineDownload;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;

final readonly class DownloadEligibility
{
    public function __construct(
        private CurrentUserAuthorityReader $authorities,
        private GuestAccountsInterface $guests,
        private UserSettingsContractInterface $settings,
        private PlaybackMediaAccessInterface $access,
        private VideoPortInterface $videos,
    ) {
    }

    /** Null when the member may download the video. */
    public function refusal(Uuid $member, PublicId $video): ?DownloadRefusal
    {
        $authority = $this->authorities->read($member);

        return match (true) {
            $authority === null || $authority->disabled => DownloadRefusal::AccountDisabled,
            $this->guests->isGuest($member) => DownloadRefusal::GuestAccount,
            !$this->permitted($member) => DownloadRefusal::DownloadsDisabled,
            !$this->ownLibrariesHold($member, $video) => DownloadRefusal::MediaUnavailable,
            default => null,
        };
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

    private function permitted(Uuid $member): bool
    {
        return $this->settings->setting($member->toString(), DownloadSettingDefinitions::ALLOWED)->value === true;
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
