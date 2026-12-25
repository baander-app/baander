<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Dto\VideoTitle;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Download\Application\DTO\DownloadPage;
use App\Download\Application\DTO\DownloadView;
use App\Download\Domain\Model\DownloadGroup;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * A member's downloads as they stand, each waiting one with its place in the global queue and each
 * one that holds its file with the transfer URL of the session that asks, read at the time of the
 * question. Other members' downloads count toward a place but are never shown.
 */
final readonly class DownloadListing
{
    public const array GROUPS = [DownloadGroup::Kept->value, DownloadGroup::Undelivered->value];
    public const int MAXIMUM_LIMIT = 100;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private VideoTitleReadInterface $titles,
        private MediaReadScopeProviderInterface $scopes,
        private TransferUrls $transferUrls,
    ) {
    }

    /**
     * The member's downloads, newest first, to one device or to all of them.
     *
     * @param ?string $group one of GROUPS, or null for every download, ended ones included
     * @param ?int $limit the length of a page, or null for the whole list
     *
     * @throws InvalidInputException when the cursor names none of the member's downloads
     */
    public function list(Uuid $member, ?PublicId $device = null, ?string $group = null, ?int $limit = null, ?PublicId $cursor = null): DownloadPage
    {
        $after = $cursor === null ? null : $this->downloads->findByPublicId($cursor);
        if ($cursor !== null && $after?->getUserId()->equals($member) !== true) {
            throw new InvalidInputException('The cursor names no download. Start again from the first page.');
        }
        $found = $this->downloads->findOwnedBy(
            $member,
            $device,
            $group === null ? null : DownloadGroup::from($group),
            $limit === null ? null : $limit + 1,
            $after?->getId(),
        );
        $page = array_slice($found, 0, $limit);

        return new DownloadPage(
            $this->views($member, $page),
            count($found) > count($page) ? array_last($page)?->getPublicId() : null,
            $this->downloads->countUndelivered($member, $device),
        );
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
        $videoIds = self::videoIds($downloads);
        $videos = $this->titles->publicIdsOf($videoIds);
        $titles = $this->titles->titlesOf($videoIds, $this->scopes->forUser($member)->getLibraries());
        $transferUrl = $this->transferUrls->forRequest();

        return array_map(static function (OfflineDownload $download) use ($positions, $videos, $titles, $transferUrl): DownloadView {
            $video = (string) $download->getVideoId()?->toString();
            $title = $titles[$video] ?? null;

            return new DownloadView(
                $download,
                $videos[$video] ?? null,
                $title,
                $title === null ? null : self::fileName($download, $title),
                $positions[$download->getId()->toString()] ?? null,
                $transferUrl($download),
            );
        }, $downloads);
    }

    /**
     * @param list<OfflineDownload> $downloads
     * @return list<Uuid>
     */
    public static function videoIds(array $downloads): array
    {
        return array_map(static fn (OfflineDownload $download): ?Uuid => $download->getVideoId(), $downloads)
            |> array_filter(...)
            |> array_values(...);
    }

    private static function fileName(OfflineDownload $download, VideoTitle $title): string
    {
        $extension = $download->getSelection()->original ? pathinfo($title->filename, PATHINFO_EXTENSION) : DownloadFileName::CONVERTED_EXTENSION;

        return DownloadFileName::of($title, $extension, $download->getPublicId())[0];
    }

    /** Only a waiting conversion has a place in the queue. */
    private static function waits(OfflineDownload $download): bool
    {
        return in_array($download->getDownloadState(), [DownloadState::Queued, DownloadState::Paused], true) && !$download->getSelection()->original;
    }
}
