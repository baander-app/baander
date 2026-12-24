<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\PeopleDirectoryInterface;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Download\Application\DTO\AdminDownloadOverview;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

/**
 * Every member's downloads as administrators see them: their holder, video title, device, state,
 * reason, size and age, together with the storage the downloads account for against the limit.
 */
final readonly class AdminDownloadListing
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAXIMUM_LIMIT = 100;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private VideoTitleReadInterface $titles,
        private PeopleDirectoryInterface $people,
        private StorageAdmission $admission,
    ) {
    }

    /**
     * The newest downloads, or those that follow one of them.
     *
     * @throws InvalidInputException when the limit is out of range or the cursor names no download
     */
    public function overview(int $limit = self::DEFAULT_LIMIT, ?PublicId $cursor = null): AdminDownloadOverview
    {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new InvalidInputException(sprintf('The limit must be between 1 and %d.', self::MAXIMUM_LIMIT));
        }
        $after = $cursor === null ? null : $this->downloads->findByPublicId($cursor)?->getId()
            ?? throw new InvalidInputException('The cursor names no download. Start again from the first page.');
        $found = $this->downloads->findPageForAdmin($limit + 1, $after);
        $page = array_slice($found, 0, $limit);

        return new AdminDownloadOverview(
            $this->views($page),
            count($found) > $limit ? $page[$limit - 1]->getPublicId() : null,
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
