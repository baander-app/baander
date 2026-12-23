<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\PeopleDirectoryInterface;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Download\Application\DTO\AdminDownloadOverview;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/**
 * Every member's downloads as administrators see them: their holder, video title, device, state,
 * reason, size and age, together with the storage the downloads account for against the limit.
 */
final readonly class AdminDownloadListing
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private VideoTitleReadInterface $titles,
        private PeopleDirectoryInterface $people,
        private StorageAdmission $admission,
    ) {
    }

    public function overview(): AdminDownloadOverview
    {
        return new AdminDownloadOverview(
            $this->views($this->downloads->findAllForAdmin()),
            $this->downloads->storageInUse(),
            $this->admission->limit(),
        );
    }

    public function view(OfflineDownload $download): AdminDownloadView
    {
        return $this->views([$download])[0];
    }

    /**
     * @param list<OfflineDownload> $downloads
     * @return list<AdminDownloadView>
     */
    private function views(array $downloads): array
    {
        $userIds = [];
        foreach ($downloads as $download) {
            $userIds[$download->getUserId()->toString()] = $download->getUserId();
        }
        $people = $this->people->findByIds(array_values($userIds));
        $videoIds = DownloadListing::videoIds($downloads);
        $videos = $this->titles->publicIdsOf($videoIds);
        $titles = $this->titles->titlesOf($videoIds, LibraryReadScope::unrestricted());
        $now = new DateTimeImmutable();
        $views = [];
        foreach ($downloads as $download) {
            $video = (string) $download->getVideoId()?->toString();
            $person = $people[$download->getUserId()->toString()] ?? null;
            $views[] = new AdminDownloadView(
                $download,
                $videos[$video] ?? null,
                ($titles[$video] ?? null)?->title,
                $person?->publicId,
                $person?->displayName,
                self::sizeBytes($download),
                max(0, $now->getTimestamp() - $download->getState()->createdAt->getTimestamp()),
            );
        }

        return $views;
    }

    /** The file's bytes while the download holds it, or its reservation while it is in work. */
    private static function sizeBytes(OfflineDownload $download): int
    {
        $state = $download->getState();

        return match (true) {
            $state->state->holdsFile() => (int) $state->fileBytes,
            $state->state->isActive() => $state->reservedBytes,
            default => 0,
        };
    }
}
