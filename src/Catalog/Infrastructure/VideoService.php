<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use InvalidArgumentException;

final readonly class VideoService implements VideoPortInterface
{
    public function __construct(
        private VideoRepositoryInterface $videos,
        private LibraryMediaFileResolverInterface $mediaFiles,
        private VideoAvailabilityPortInterface $availability,
    ) {}

    public function getSourceMetadata(PublicId $publicId, LibraryReadScope $scope): ?VideoSourceMetadata
    {
        if (!$this->videos->isVisibleByPublicId($publicId, $scope)) {
            return null;
        }
        $video = $this->videos->findByPublicId($publicId);
        if ($video === null) {
            return null;
        }

        $paths = $this->availability->availablePaths([$video->getId()], $scope);
        foreach ($paths[$video->getId()->toString()] ?? [] as $placement) {
            try {
                $path = $this->mediaFiles->resolve($placement->libraryId, $placement->absolutePath);
            } catch (InvalidArgumentException) {
                continue;
            }
            $probe = $video->getProbe();
            $size = filesize($path);
            $filename = basename($placement->absolutePath);
            $containerFormat = $probe['containerFormat'] ?? null;

            return new VideoSourceMetadata(
                videoId: $video->getId(),
                publicId: $video->getPublicId()->toString(),
                filePath: $path,
                filename: $filename,
                size: $size === false ? 0 : $size,
                mimeType: MediaContainer::identify(
                    MediaKind::Video,
                    $containerFormat,
                    pathinfo($filename, PATHINFO_EXTENSION),
                    $probe['videoCodec'] ?? null,
                    array_map(static fn(array $stream): ?string => is_string($stream['codec'] ?? null) ? $stream['codec'] : null, $probe['audioStreams'] ?? []),
                )?->mediaType() ?? 'application/octet-stream',
                hash: $video->getHash(),
                containerFormat: $containerFormat,
                videoCodec: $probe['videoCodec'] ?? null,
                videoStreamIndex: $probe['videoStreamIndex'] ?? null,
                audioStreams: $probe['audioStreams'] ?? [],
                width: $probe['width'] ?? $video->getWidth(),
                height: $probe['height'] ?? $video->getHeight(),
                framerate: isset($probe['framerate']) ? (float) $probe['framerate'] : null,
                duration: isset($probe['duration']) ? (float) $probe['duration'] : null,
                containerStartTime: $probe['containerStartTime'] ?? null,
                videoStartTime: $probe['videoStartTime'] ?? null,
                videoTimeBase: $probe['videoTimeBase'] ?? null,
                pixFmt: $probe['pixFmt'] ?? null,
                colorSpace: $probe['colorSpace'] ?? null,
                colorRange: $probe['colorRange'] ?? null,
                sourceTimestampOrigin: $probe['sourceTimestampOrigin'] ?? null,
                hasSubtitles: ($probe['subtitleStreams'] ?? []) !== [],
                libraryId: $placement->libraryId,
                indexedPath: $placement->absolutePath,
            );
        }

        return null;
    }

    public function findByPublicId(PublicId $publicId): ?Video
    {
        return $this->videos->findByPublicId($publicId);
    }

    public function isVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): bool
    {
        return $this->videos->isVisibleByPublicId($publicId, $scope);
    }

    public function findByUuid(Uuid $id): ?Video
    {
        return $this->videos->findByUuid($id);
    }
}
