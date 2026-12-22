<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\PeopleDirectoryInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Download\Application\DTO\AdminDownloadOverview;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/**
 * Every member's downloads as administrators see them: their holder, video title, device, state,
 * reason, size and age, together with the storage the downloads account for against the limit.
 */
final readonly class AdminDownloadListing
{
    private const int BYTES_PER_GB = 1024 ** 3;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private VideoPortInterface $videos,
        private VideoTitleReadInterface $titles,
        private PeopleDirectoryInterface $people,
        private SystemSettingsPortInterface $settings,
    ) {
    }

    public function overview(): AdminDownloadOverview
    {
        return new AdminDownloadOverview(
            $this->views($this->downloads->findAllForAdmin()),
            $this->downloads->storageInUse(),
            (int) $this->settings->get(DownloadSettingDefinitions::STORAGE_LIMIT_GB) * self::BYTES_PER_GB,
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
        $now = new DateTimeImmutable();
        $views = [];
        foreach ($downloads as $download) {
            $videoId = $download->getVideoId();
            $video = $videoId === null ? null : $this->videos->findByUuid($videoId);
            $title = $videoId === null
                ? null
                : $this->titles->titleOf($videoId, LibraryReadScope::unrestricted())?->title;
            $person = $people[$download->getUserId()->toString()] ?? null;
            $views[] = new AdminDownloadView(
                $download,
                $video?->getPublicId(),
                $title,
                $person?->publicId,
                $person?->displayName,
                self::sizeBytes($download),
                max(0, $now->getTimestamp() - $download->getState()->createdAt->getTimestamp()),
            );
        }

        return $views;
    }

    /** The prepared file's bytes, or the reservation while a conversion is in work; an Original's source file size otherwise. */
    private static function sizeBytes(OfflineDownload $download): int
    {
        $state = $download->getState();
        if ($state->fileBytes !== null) {
            return $state->fileBytes;
        }
        if ($download->getSelection()->original) {
            return $state->sourcePin->sizeBytes;
        }

        return $state->reservedBytes;
    }
}
