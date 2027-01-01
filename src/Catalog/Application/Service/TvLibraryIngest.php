<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Dto\KnownVideoFiles;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Domain\Service\VideoName\EpisodeNameParser;
use App\Catalog\Domain\ValueObject\VideoName\EpisodeName;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use LogicException;

final readonly class TvLibraryIngest
{
    public function __construct(
        private TvCatalogRepositoryInterface $catalog,
        private VideoRepositoryInterface $videos,
        private LibraryMediaFilesInterface $mediaFiles,
        private EpisodeNameParser $parser,
    ) {
    }

    public function accepts(DiscoveredFile $file): bool
    {
        return !$this->parser->parse($file->relativePath)->sample;
    }

    /**
     * The folder lock covers its series, seasons and episodes. The hash lock also serializes
     * videos whose observations are under different folders or libraries. The series of the files and those that have the
     * folders are locked in the order of their IDs, because an import of another folder can need the same two.
     *
     * @param non-empty-list<DiscoveredFile> $files
     */
    public function prepareBatch(Uuid $library, array $files): KnownVideoFiles
    {
        $keys = [];
        $folders = [];
        foreach ($files as $file) {
            $folder = $this->folderOf($file->relativePath);
            $folders[$folder] = true;
            $keys[] = 'video-hash:' . $file->hash;
            $keys[] = 'video-tv-folder:' . $library->toString() . ':' . $folder;
        }
        $this->catalog->lockImportIdentities($keys);

        $known = $arrivals = [];
        foreach ($files as $file) {
            $video = $this->videos->findByHash($file->hash);
            if ($video === null) {
                continue;
            }
            $placement = $this->catalog->findPlacement($library, $video->getId());
            if ($placement === null || $this->isDuplicate($placement, $file)) {
                continue;
            }
            $seriesId = $placement->getSeriesId();
            $series = $seriesId === null ? null : $this->catalog->findSeriesByUuid($seriesId);
            if ($series !== null) {
                $folder = $this->folderOf($file->relativePath);
                $known[$folder] = $series->getId();
                if ($this->folderOf($placement->getRelativePath()) !== $folder) {
                    $arrivals[$folder] = true;
                }
            }
        }
        $owners = array_map(
            // A folder such as "24" is an integer as an array key.
            fn (int|string $folder): ?Uuid => $this->catalog->findSeriesByFolder($library, (string) $folder)?->getId(),
            array_keys($folders),
        );
        $series = [];
        foreach (array_filter([...array_values($known), ...$owners]) as $id) {
            $series[$id->toString()] = $id;
        }
        ksort($series, SORT_STRING);
        array_walk($series, $this->catalog->lockSeriesForPlacement(...));

        return new KnownVideoFiles(
            self::libraryRoot($files[0]),
            $known,
            $this->catalog->assignedVideosAtPaths($library, array_column($files, 'relativePath')),
            $arrivals,
        );
    }

    public function ingestFile(Uuid $library, DiscoveredFile $file, Video $video, KnownVideoFiles $known): void
    {
        $name = $this->parser->parse($file->relativePath);
        $folder = $this->folder($name);
        $existing = $this->catalog->findPlacement($library, $video->getId());
        $ownerId = $existing?->getSeriesId();
        $series = isset($known->titles[$folder]) ? $this->catalog->findSeriesByUuid($known->titles[$folder]) : null;
        $series ??= ($ownerId === null ? null : $this->catalog->findSeriesByUuid($ownerId))
            ?? $this->seriesOfFolder($library, $folder, $known->root);
        $series = $this->lockPlacementOwners($series, $ownerId);
        if ($existing !== null) {
            $existing = $this->catalog->findPlacement($library, $video->getId());
        }
        if ($existing !== null && $this->isDuplicate($existing, $file)) {
            $this->recordDuplicate($existing, $file);

            return;
        }

        if ($series === null) {
            $series = TvSeries::create($library, $folder, $name->title, $name->year);
            $this->catalog->saveSeries($series);
            $this->catalog->flush();
        }

        if ($existing !== null) {
            $this->updateObservation($existing, $file, $name);
        } else {
            $placement = VideoPlacement::create($library, $video->getId(), $file->relativePath, $name->jsonSerialize(), seriesId: $series->getId());
            $previous = $this->replacedAssignment($series, $file, $known);
            if ($previous !== null) {
                $placement->copyAssignmentFrom($previous);
            } elseif ($name->extraKind !== null) {
                $placement->assignExtra($name->extraKind);
            } else {
                $this->placeEpisodes($series, $name, $placement);
            }
            $this->catalog->savePlacement($placement);
        }

        $this->catalog->flush();
    }

    /**
     * Ends the batch. A renamed series gets its new folder last: the folder is part of a unique key, and the members
     * who write about the series wait from a change of it to the commit.
     */
    public function flush(KnownVideoFiles $known): void
    {
        $this->catalog->flush();
        foreach ($known->titles as $folder => $id) {
            $series = $this->catalog->findSeriesByUuid($id);
            // The import of a folder can come again, and a series can have files in two of them. Only one that arrived moves it.
            if (isset($known->arrivals[$folder]) || ($series !== null && !$this->filesOf($series, $known->root)->areIn($series->getFolderPath()))) {
                $this->moveInto((string) $folder, $id, $known->root);
            }
        }
    }

    /**
     * A series that still has files in the folder keeps it, also when files of another one came into it. One without goes
     * where its files are: the scan can have read them before, and then no other import names their folder.
     */
    private function moveInto(string $folder, Uuid $id, string $root): void
    {
        $series = $this->catalog->lockSeriesForPlacement($id);
        if ($series === null || $series->getFolderPath() === $folder) {
            return;
        }
        $owner = $this->catalog->findSeriesByFolder($series->getLibraryId(), $folder);
        if ($owner !== null) {
            $files = $this->filesOf($owner, $root);
            if ($files->areIn($folder)) {
                return;
            }
            $this->vacateFolder($owner, $folder);
        }
        $this->relocate($series, $folder);
        $beside = $owner === null ? null : $files->folderBeside($folder);
        if ($beside !== null) {
            $this->moveInto($beside, $owner->getId(), $root);
        }
    }

    /**
     * The series in the folder. One whose files are in another folder now was renamed, and this is the folder of a new one.
     * One whose files are nowhere stays: new versions of them come into the same folder.
     */
    private function seriesOfFolder(Uuid $library, string $folder, string $root): ?TvSeries
    {
        $series = $this->catalog->findSeriesByFolder($library, $folder);
        if ($series === null) {
            return null;
        }
        $files = $this->filesOf($series, $root);
        $renamed = $files->areIn($folder) ? null : $files->renamedFolder($folder);
        if ($renamed === null) {
            return $series;
        }
        $this->vacateFolder($series, $folder);
        $this->moveInto($renamed, $series->getId(), $root);

        return null;
    }

    private function filesOf(TvSeries $series, string $root): TitleFiles
    {
        return new TitleFiles($this->mediaFiles, $series->getLibraryId(), $root, $this->catalog->filesOfSeries($series->getId()), $this->folderOf(...));
    }

    /**
     * Takes the folder from a series without files in it. Its ID, which is the name of no folder, holds the place in the
     * unique key until an import finds its files in another folder. When they were deleted, that is for good.
     */
    private function vacateFolder(TvSeries $series, string $folder): void
    {
        $current = $this->catalog->lockSeriesForPlacement($series->getId());
        if ($current?->getFolderPath() === $folder) {
            $this->relocate($current, $current->getId()->toString());
        }
    }

    private function relocate(TvSeries $series, string $folder): void
    {
        $series->relocate($folder);
        $this->catalog->saveSeries($series);
        $this->catalog->flush();
    }

    private function lockPlacementOwners(?TvSeries $series, ?Uuid $ownerId): ?TvSeries
    {
        $ids = [];
        foreach ([$ownerId, $series?->getId()] as $id) {
            if ($id !== null) {
                $ids[$id->toString()] = $id;
            }
        }
        ksort($ids, SORT_STRING);
        $locked = [];
        foreach ($ids as $key => $id) {
            $locked[$key] = $this->catalog->lockSeriesForPlacement($id);
        }

        return $series === null ? null : ($locked[$series->getId()->toString()] ?? null);
    }

    private function folderOf(string $relativePath): string
    {
        $folder = strstr($relativePath, '/', true);

        return $folder !== false && $folder !== '' ? $folder : $this->folder($this->parser->parse($relativePath));
    }

    private function folder(EpisodeName $name): string
    {
        return $name->seriesFolder !== '' ? $name->seriesFolder : $name->title;
    }

    private function placeEpisodes(TvSeries $series, EpisodeName $name, VideoPlacement $placement): void
    {
        [$episodes, $pending] = $this->episodes($series, $name);
        if ($episodes === []) {
            $placement->review('no_candidates');

            return;
        }
        $episodeIds = array_map(static fn (TvEpisode $episode): Uuid => $episode->getId(), $episodes);
        $route = $this->route($name->jsonSerialize());
        $collision = false;
        foreach ($this->catalog->unassignedPlacementsByEpisodes($series->getId(), $episodeIds) as $other) {
            if ($this->route($other->getRawParse()) === $route) {
                continue;
            }
            $other->review('episode_collision');
            $this->catalog->savePlacement($other);
            $collision = true;
        }
        if ($collision) {
            $placement->review('episode_collision');

            return;
        }
        $placement->assignEpisodes($episodeIds);
        if ($pending) {
            $placement->review('no_candidates');
        }
    }

    /** @return array{list<TvEpisode>, bool} */
    private function episodes(TvSeries $series, EpisodeName $name): array
    {
        $id = $series->getId();
        $matched = $series->getMatchedProvider() !== null;
        if ($name->seasonNumber !== null && $name->episodeNumbers !== []) {
            return $this->numberedEpisodes($id, $name->seasonNumber, $name->episodeNumbers, $matched);
        }
        if ($name->absoluteNumber !== null) {
            $existing = $this->catalog->findEpisodeByAbsoluteNumber($id, $name->absoluteNumber);
            if ($existing !== null) {
                return [[$existing], false];
            }
            if (!$matched) {
                $episode = TvEpisode::create($id, null, null, 'Episode ' . $name->absoluteNumber, absoluteNumber: $name->absoluteNumber);

                return [[$this->saveEpisode($episode)], false];
            }
        } elseif ($name->airDate !== null) {
            $existing = $this->catalog->episodesByAirDate($id, $name->airDate);
            if (count($existing) === 1) {
                return [$existing, false];
            }
            if (!$matched && $existing === []) {
                $episode = TvEpisode::create($id, null, null, $name->airDate, airDate: new DateTimeImmutable($name->airDate));

                return [[$this->saveEpisode($episode)], false];
            }
        }

        return [[], false];
    }

    /**
     * @param list<int> $numbers
     * @return array{list<TvEpisode>, bool}
     */
    private function numberedEpisodes(Uuid $series, int $seasonNumber, array $numbers, bool $matched): array
    {
        $episodes = [];
        $pending = false;
        $season = null;
        foreach ($numbers as $number) {
            if ($number <= 0) {
                continue;
            }
            $episode = $this->catalog->findEpisodeByNumber($series, $seasonNumber, $number);
            if ($episode === null) {
                $season ??= $this->season($series, $seasonNumber);
                $episode = $this->saveEpisode(TvEpisode::create($series, $season->getId(), $number, 'Episode ' . $number));
                $pending = $matched;
            } elseif ($matched && $episode->getProviderId() === null) {
                $pending = true;
            }
            $episodes[] = $episode;
        }

        return [$episodes, $pending];
    }

    private function season(Uuid $series, int $number): TvSeason
    {
        $season = $this->catalog->findSeason($series, $number);
        if ($season === null) {
            $season = TvSeason::create($series, $number);
            $this->catalog->saveSeason($season);
            $this->catalog->flush();
        }

        return $season;
    }

    private function saveEpisode(TvEpisode $episode): TvEpisode
    {
        $this->catalog->saveEpisode($episode);
        $this->catalog->flush();

        return $episode;
    }

    /** @param array<string, mixed> $raw */
    private function route(array $raw): ?string
    {
        return match (true) {
            ($raw['episodeNumbers'] ?? []) !== [] => 'numbered',
            isset($raw['absoluteNumber']) => 'absolute',
            isset($raw['airDate']) => 'date',
            default => null,
        };
    }

    private function isDuplicate(VideoPlacement $placement, DiscoveredFile $file): bool
    {
        $oldPath = $placement->getRelativePath();

        return $oldPath !== $file->relativePath && $this->hasHashAt($placement->getLibraryId(), $oldPath, $file, $file->hash);
    }

    private function recordDuplicate(VideoPlacement $placement, DiscoveredFile $file): void
    {
        $duplicates = $this->currentDuplicates($placement, $file, $placement->getRelativePath());
        $duplicates[] = $file->relativePath;
        $raw = $placement->getRawParse();
        $raw['duplicatePaths'] = array_values(array_unique($duplicates));
        $placement->observe($placement->getRelativePath(), $raw);
        $placement->review('duplicate_file');
        $this->catalog->savePlacement($placement);
        $this->catalog->flush();
    }

    private function updateObservation(VideoPlacement $placement, DiscoveredFile $file, EpisodeName $name): void
    {
        $raw = $name->jsonSerialize();
        $duplicates = $this->currentDuplicates($placement, $file, $file->relativePath);
        if ($duplicates !== []) {
            $raw['duplicatePaths'] = $duplicates;
        } elseif ($placement->getReviewReason() === 'duplicate_file') {
            $placement->review(null);
        }
        $placement->observe($file->relativePath, $raw);
        $this->catalog->savePlacement($placement);
    }

    /**
     * The other files that hold the video, among them those in doubt, whose drive may only be
     * disconnected: a scan that finds them unchanged later does not report them again.
     *
     * @return list<string>
     */
    private function currentDuplicates(VideoPlacement $placement, DiscoveredFile $file, string $mainPath): array
    {
        $paths = array_unique([...$this->duplicatePaths($placement), $placement->getRelativePath()]);

        return array_filter(
            $paths,
            fn (string $path): bool => $path !== $mainPath
                && $this->hasHashAt($placement->getLibraryId(), $path, $file, $file->hash, orInDoubt: true),
        ) |> array_values(...);
    }

    /** @return list<string> */
    private function duplicatePaths(VideoPlacement $placement): array
    {
        $paths = $placement->getRawParse()['duplicatePaths'] ?? [];

        return is_array($paths) ? array_values(array_filter($paths, is_string(...))) : [];
    }

    /** The place that an administrator gave to the file which was at the path before the batch. */
    private function replacedAssignment(TvSeries $series, DiscoveredFile $file, KnownVideoFiles $known): ?VideoPlacement
    {
        $latest = array_map(
            fn (Uuid $video): ?VideoPlacement => $this->catalog->findPlacement($series->getLibraryId(), $video),
            $known->assigned[$file->relativePath] ?? [],
        ) |> (static fn (array $placements): ?VideoPlacement => array_find(
            $placements,
            static fn (?VideoPlacement $placement): bool => $placement?->isAssigned() === true && $placement->getSeriesId()?->equals($series->getId()) === true,
        ));
        if ($latest === null) {
            return null;
        }
        $oldHash = $this->videos->findByUuid($latest->getVideoId())?->getHash();
        if ($oldHash === null || $oldHash === $file->hash) {
            return null;
        }
        foreach ($this->duplicatePaths($latest) as $path) {
            if ($this->hasHashAt($series->getLibraryId(), $path, $file, $oldHash, orInDoubt: true)) {
                return null;
            }
        }

        return $latest;
    }

    private function hasHashAt(Uuid $library, string $relativePath, DiscoveredFile $reference, string $hash, bool $orInDoubt = false): bool
    {
        $absolutePath = self::libraryRoot($reference) . '/' . $relativePath;

        if (($this->mediaFiles->findAvailableHashesByPaths($library, [$absolutePath])[$absolutePath] ?? null) !== $hash) {
            return false;
        }
        $missing = $this->mediaFiles->markMissingUnavailable($library, [$absolutePath]);

        return $missing === [] || ($orInDoubt && ($missing[$absolutePath] ?? null) !== null);
    }

    private static function libraryRoot(DiscoveredFile $file): string
    {
        $suffix = '/' . $file->relativePath;

        return str_ends_with($file->absolutePath, $suffix)
            ? substr($file->absolutePath, 0, -strlen($suffix))
            : throw new LogicException('A discovered video path must match its relative observation.');
    }
}
