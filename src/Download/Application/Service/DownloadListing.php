<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadView;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * A member's downloads as they stand, each waiting one with its place in the global queue and each
 * one that holds its file with the transfer URL of the session that asks, read at the time of the
 * question. Other members' downloads count toward a place but are never shown.
 */
final readonly class DownloadListing
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private VideoPortInterface $videos,
        private TransferUrls $transferUrls,
    ) {
    }

    /**
     * The member's downloads, newest first, to one device or to all of them.
     *
     * @return list<DownloadView>
     */
    public function list(Uuid $member, ?PublicId $device = null): array
    {
        return $this->views($member, $this->downloads->findOwnedBy($member, $device));
    }

    /** Null for another member's download or none. */
    public function show(Uuid $member, PublicId $download): ?DownloadView
    {
        $found = $this->downloads->findByPublicId($download);

        return $found === null || !$found->getUserId()->equals($member) ? null : $this->view($found);
    }

    public function view(OfflineDownload $download): DownloadView
    {
        return $this->views($download->getUserId(), [$download])[0];
    }

    /**
     * @param list<OfflineDownload> $downloads
     * @return list<DownloadView>
     */
    private function views(Uuid $member, array $downloads): array
    {
        $positions = array_any($downloads, self::waits(...)) ? $this->downloads->queuePositions($member) : [];
        $videos = [];
        $views = [];
        $transferUrl = $this->transferUrls->forRequest();
        foreach ($downloads as $download) {
            $video = $download->getVideoId();
            $key = $video?->toString();
            if ($key !== null && !array_key_exists($key, $videos)) {
                $videos[$key] = $this->videos->findByUuid($video)?->getPublicId();
            }
            $views[] = new DownloadView(
                $download,
                $key === null ? null : $videos[$key],
                $positions[$download->getId()->toString()] ?? null,
                $transferUrl($download),
            );
        }

        return $views;
    }

    /** Only a waiting conversion has a place in the queue. */
    private static function waits(OfflineDownload $download): bool
    {
        return in_array($download->getDownloadState(), [DownloadState::Queued, DownloadState::Paused], true) && !$download->getSelection()->original;
    }
}
