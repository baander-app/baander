<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Dto\AvailableDiscTitle;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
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
        private DiscTitleAvailability $discTitles,
        private LibraryDiscBackupsInterface $discBackups,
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
        $bound = $this->discTitles->bound([$video->getId()]);
        if ($bound !== []) {
            $disc = $this->discTitles->available($bound, $scope)[$video->getId()->toString()] ?? null;

            return $disc === null ? null : $this->discSource($video, $disc);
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

            return self::metadata(
                $video,
                $path,
                $filename,
                $size === false ? 0 : $size,
                MediaContainer::identify(
                    MediaKind::Video,
                    $probe['containerFormat'] ?? null,
                    pathinfo($filename, PATHINFO_EXTENSION),
                    $probe['videoCodec'] ?? null,
                    array_map(static fn(array $stream): ?string => is_string($stream['codec'] ?? null) ? $stream['codec'] : null, $probe['audioStreams'] ?? []),
                )?->mediaType() ?? 'application/octet-stream',
                $video->getHash(),
                isset($probe['duration']) ? (float) $probe['duration'] : null,
                $placement->libraryId,
                $placement->absolutePath,
            );
        }

        return null;
    }

    /**
     * A disc title opens through FFmpeg's disc input at the backup, never as a file of its own, and
     * its presentation identity follows the revision of the disc's title table.
     */
    private function discSource(Video $video, AvailableDiscTitle $disc): ?VideoSourceMetadata
    {
        try {
            $paths = $this->discBackups->resolve($disc->backup);
        } catch (InvalidArgumentException) {
            return null;
        }
        $size = is_file($paths->inputPath) ? filesize($paths->inputPath) : false;

        return self::metadata(
            $video,
            $paths->inputPath,
            basename($paths->backupPath),
            $size === false ? 0 : $size,
            'application/octet-stream',
            $disc->bound->binding->sourceIdentity(),
            $disc->title['duration'],
            $disc->backup->libraryId,
            $paths->backupPath,
            $disc->bound->binding->title,
            array_map(static fn (array $chapter): float => $chapter['start'], $disc->title['chapters']),
            $disc->title['entryPoints'] ?? [],
            $disc->title['keyframeGap'] ?? null,
            $disc->title['linear'] ?? true,
        );
    }

    /**
     * @param list<float> $chapterStarts
     * @param list<array{search: float, start: float}>|list<array{offset: int, start: float}> $entryPoints
     */
    private static function metadata(
        Video $video,
        string $path,
        string $filename,
        int $size,
        string $mimeType,
        string $hash,
        ?float $duration,
        Uuid $libraryId,
        string $indexedPath,
        ?DiscTitle $discTitle = null,
        array $chapterStarts = [],
        array $entryPoints = [],
        ?float $keyframeGap = null,
        bool $playsWhole = true,
    ): VideoSourceMetadata {
        $probe = $video->getProbe();

        return new VideoSourceMetadata(
            videoId: $video->getId(),
            publicId: $video->getPublicId()->toString(),
            filePath: $path,
            filename: $filename,
            size: $size,
            mimeType: $mimeType,
            hash: $hash,
            containerFormat: $probe['containerFormat'] ?? null,
            videoCodec: $probe['videoCodec'] ?? null,
            videoStreamIndex: $probe['videoStreamIndex'] ?? null,
            audioStreams: $probe['audioStreams'] ?? [],
            width: $probe['width'] ?? $video->getWidth(),
            height: $probe['height'] ?? $video->getHeight(),
            framerate: isset($probe['framerate']) ? (float) $probe['framerate'] : null,
            duration: $duration,
            containerStartTime: $probe['containerStartTime'] ?? null,
            videoStartTime: $probe['videoStartTime'] ?? null,
            videoTimeBase: $probe['videoTimeBase'] ?? null,
            pixFmt: $probe['pixFmt'] ?? null,
            colorSpace: $probe['colorSpace'] ?? null,
            colorRange: $probe['colorRange'] ?? null,
            sourceTimestampOrigin: $probe['sourceTimestampOrigin'] ?? null,
            hasSubtitles: ($probe['subtitleStreams'] ?? []) !== [],
            libraryId: $libraryId,
            indexedPath: $indexedPath,
            discTitle: $discTitle,
            chapterStarts: $chapterStarts,
            entryPoints: $entryPoints,
            keyframeGap: $keyframeGap,
            dolbyVisionProfile: is_int($probe['dolbyVisionProfile'] ?? null) ? $probe['dolbyVisionProfile'] : null,
            playsWhole: $playsWhole,
            sampleAspectRatio: is_numeric($probe['sampleAspectRatio'] ?? null) ? (float) $probe['sampleAspectRatio'] : 1.0,
        );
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

    public function libraryIds(Uuid $id): array
    {
        $video = $this->videos->findByUuid($id);

        return $video === null ? [] : $this->videos->getLibraryIdsByPublicId($video->getPublicId(), LibraryReadScope::unrestricted());
    }
}
