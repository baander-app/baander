<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Dto\AvailableDiscTitle;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Domain\ReadModel\VideoPlacementPath;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * A file's Video is available while the library index holds its content at a placement's path or at
 * one of its recorded copies, which a scan that finds them unchanged does not report again. A disc
 * title's Video is available while its backup is observed present with a confirmed title
 * table that matches the title's probe, whether or not the title has a placement.
 */
final readonly class VideoAvailability implements VideoAvailabilityPortInterface
{
    public function __construct(
        private VideoRepositoryInterface $videos,
        private LibraryMediaFilesInterface $files,
        private DiscTitleAvailability $discTitles,
    ) {}

    public function availablePaths(array $videoIds, LibraryReadScope $scope): array
    {
        $discs = $this->discTitles->bound($videoIds);
        $available = array_map(
            static fn (AvailableDiscTitle $title): array => [new VideoPlacementPath(
                $title->bound->binding->videoId,
                $title->backup->libraryId,
                $title->bound->videoPath,
                $title->bound->videoHash,
            )],
            $this->discTitles->available($discs, $scope),
        );
        $fileVideoIds = array_values(array_filter($videoIds, static fn (Uuid $id): bool => !isset($discs[$id->toString()])));
        $libraries = [];
        foreach ($this->videos->placementPaths($fileVideoIds, $scope) as $path) {
            $libraries[$path->libraryId->toString()][] = $path;
        }
        foreach ($libraries as $paths) {
            $absolutePaths = array_map(static fn (VideoPlacementPath $path): string => $path->absolutePath, $paths);
            $hashes = $this->files->findAvailableHashesByPaths($paths[0]->libraryId, $absolutePaths);
            foreach ($paths as $path) {
                if (($hashes[$path->absolutePath] ?? null) === $path->hash) {
                    $available[$path->videoId->toString()][] = $path;
                }
            }
        }

        return $available;
    }

    public function forVideos(array $videoIds, LibraryReadScope $scope): array
    {
        $paths = $this->availablePaths($videoIds, $scope);
        $available = [];
        foreach ($videoIds as $id) {
            $available[$id->toString()] = isset($paths[$id->toString()]);
        }

        return $available;
    }
}
