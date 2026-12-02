<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\Repository\MovieRepositoryInterface;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Domain\Service\VideoName\MovieNameParser;
use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\ResolvedDiscBackup;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Port\VideoProbePortInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Binds every title of a confirmed disc backup to its own Video and places the feature title, the
 * longest linear one with ties going to the lowest number, on the movie of the backup's folder. Other
 * titles stay bound for authored menus without becoming versions or extras. Titles are probed
 * outside the write transaction, and only when their binding is new, was probed for another
 * revision of the disc, or has no usable probe; a title whose probe fails is bound with an empty
 * probe and is not playable. A DVD title shorter than a second holds only cells under a second,
 * which FFmpeg's DVD demuxer refuses as padding, so it is bound the same way without a probe.
 *
 * @phpstan-import-type DiscMetadata from DiscBackupObserved
 * @phpstan-import-type DiscTitleMetadata from DiscBackupObserved
 */
final readonly class MovieDiscIngest
{
    public function __construct(
        private LibraryDiscBackupsInterface $backups,
        private DiscTitleBindingRepositoryInterface $bindings,
        private VideoRepositoryInterface $videos,
        private MovieRepositoryInterface $movies,
        private TvCatalogRepositoryInterface $placements,
        private MovieNameParser $names,
        private VideoProbePortInterface $probe,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Acts on the backup's current observation, which may be newer than the message that asked.
     *
     * @return bool whether the feature title received a new placement on a movie
     */
    public function ingest(Uuid $backupId): bool
    {
        $backup = $this->confirmed($backupId);
        if ($backup === null) {
            return false;
        }
        try {
            $paths = $this->backups->resolve($backup);
        } catch (InvalidArgumentException $refused) {
            $this->logger->warning('A disc backup cannot be opened inside its library', [
                'backup_id' => $backupId->toString(),
                'relative_path' => $backup->relativePath,
                'error' => $refused->getMessage(),
            ]);

            return false;
        }
        $revision = DiscSourceRevision::of(self::metadata($backup));
        $probes = $this->probeOutdatedTitles($backup, $paths, $revision);

        return $this->transaction->run(fn (): bool => $this->bind($backupId, $paths, $revision, $probes));
    }

    /**
     * @param array<string, array<string, mixed>> $probes stored probes by title key; an empty probe failed
     */
    private function bind(Uuid $backupId, ResolvedDiscBackup $paths, string $revision, array $probes): bool
    {
        $backup = $this->confirmed($backupId);
        // The delete hold is taken before the import identities, in the order file imports take them.
        if ($backup === null || $this->mediaFiles->isHeldByDeleteForImport($backup->libraryId)) {
            return false;
        }
        $name = $this->names->parse($backup->relativePath);
        $folder = $name->folderPath !== '' ? $name->folderPath : $backup->relativePath;
        $this->placements->lockImportIdentities([
            'disc-backup:' . $backupId->toString(),
            'video-movie-folder:' . $backup->libraryId->toString() . ':' . $folder,
        ]);
        // A newer scan changed the disc while this one probed; its own message binds that revision.
        if (DiscSourceRevision::of(self::metadata($backup)) !== $revision) {
            return false;
        }

        $bindings = $this->bindings->findByBackup($backupId);
        $videoIds = [];
        foreach (self::metadata($backup)['titles'] as $title) {
            $videoIds[$title['key']] = $this->bindTitle($backupId, $paths, $revision, $title, $bindings[$title['key']] ?? null, $probes);
        }
        $feature = self::featureKey(self::metadata($backup)['titles']);
        if ($feature === null) {
            return false;
        }
        // A title the disc no longer lists keeps its binding, and a placement it held as the feature goes.
        $others = (array_map(static fn (DiscTitleBinding $binding): Uuid => $binding->videoId, $bindings) + $videoIds)
            |> (static fn (array $ids): array => array_diff_key($ids, [$feature => true]))
            |> array_values(...);

        return $this->placeFeature($backup, $videoIds[$feature], $others);
    }

    /**
     * @param DiscTitleMetadata $title
     * @param array<string, array<string, mixed>> $probes
     */
    private function bindTitle(
        Uuid $backupId,
        ResolvedDiscBackup $paths,
        string $revision,
        array $title,
        ?DiscTitleBinding $binding,
        array $probes,
    ): Uuid {
        $discTitle = DiscTitle::fromKey($title['key']);
        $probe = $probes[$title['key']] ?? null;
        if ($binding !== null) {
            if ($probe === null) {
                return $binding->videoId;
            }
            $video = $this->videos->findFreshByUuid($binding->videoId)
                ?? throw new InvalidArgumentException('A bound disc title lost its Video.');
            $this->applyProbe($video, $probe, $title);
            $this->videos->save($video);
            $this->bindings->save($binding->withRevision($revision));

            return $binding->videoId;
        }

        $hash = DiscTitleBinding::videoHash($backupId, $discTitle);
        $video = $this->videos->findByHash($hash) ?? Video::create(
            path: $paths->backupPath,
            hash: $hash,
            duration: (int) round($title['duration']),
        );
        $this->applyProbe($video, $probe ?? [], $title);
        $this->videos->save($video);
        $this->bindings->save(new DiscTitleBinding($video->getId(), $backupId, $discTitle, $revision));

        return $video->getId();
    }

    /**
     * Places the feature on the movie a placement of this backup already names, else on the movie
     * of the backup's folder, else on a new movie. A former feature of the same backup leaves the
     * movie, so the backup stays one source.
     *
     * @param list<Uuid> $otherVideoIds
     * @return bool whether the feature's placement is new
     */
    private function placeFeature(DiscBackupObserved $backup, Uuid $featureVideoId, array $otherVideoIds): bool
    {
        $libraryId = $backup->libraryId;
        $name = $this->names->parse($backup->relativePath);
        $folder = $name->folderPath !== '' ? $name->folderPath : $backup->relativePath;
        $placement = $this->placements->findPlacement($libraryId, $featureVideoId);
        $movieId = $placement?->getMovieId();
        $former = null;
        foreach ($otherVideoIds as $videoId) {
            $other = $this->placements->findPlacement($libraryId, $videoId);
            if ($other === null) {
                continue;
            }
            $movieId ??= $other->getMovieId();
            $former ??= $other;
            if ($other->getMovieId() !== null) {
                $this->movies->removeVideoForImport($other->getMovieId(), $videoId);
            }
            $this->placements->removePlacement($other);
        }
        $movie = ($movieId === null ? null : $this->movies->findByUuid($movieId))
            ?? $this->movies->findByPlacementFolder($libraryId, $folder)
            ?? $this->createMovie($libraryId, $name->title, $name->year, $backup->relativePath);

        $created = $placement === null;
        if ($placement === null) {
            $placement = VideoPlacement::create(
                $libraryId,
                $featureVideoId,
                $backup->relativePath,
                $name->jsonSerialize(),
                movieId: $movie->getId(),
                extraKind: $name->extraKind,
            );
            if ($former !== null) {
                $placement->copyAssignmentFrom($former);
            }
        } else {
            $placement->observe($backup->relativePath, $name->jsonSerialize());
            $placement->applyParsedExtraKind($name->extraKind);
        }
        $this->placements->savePlacement($placement);
        if ($placement->getExtraKind() === null) {
            $this->movies->addVideoForImport($movie->getId(), $featureVideoId);
        } else {
            $this->movies->removeVideoForImport($movie->getId(), $featureVideoId);
        }
        $this->placements->flush();

        return $created;
    }

    private function createMovie(Uuid $libraryId, string $title, ?int $year, string $relativePath): Movie
    {
        // A disc folder at the library root has no folder of its own to name the movie.
        $movie = Movie::create($libraryId, trim($title) !== '' ? $title : $relativePath, $year);
        $this->movies->persist($movie);
        $this->movies->flush();

        return $movie;
    }

    /** @return array<string, array<string, mixed>> */
    private function probeOutdatedTitles(DiscBackupObserved $backup, ResolvedDiscBackup $paths, string $revision): array
    {
        $bindings = $this->bindings->findByBackup($backup->backupId);
        $metadata = self::metadata($backup);
        $probes = [];
        foreach ($metadata['titles'] as $title) {
            $binding = $bindings[$title['key']] ?? null;
            $padding = $metadata['format'] === 'dvd' && $title['duration'] < 1.0;
            if ($binding !== null && $binding->sourceRevision === $revision && ($padding || $this->isPlayable($binding->videoId))) {
                continue;
            }
            $probes[$title['key']] = $padding ? [] : $this->probeTitle($backup, $paths, $title);
        }

        return $probes;
    }

    /**
     * @param DiscTitleMetadata $title
     * @return array<string, mixed> the stored probe, empty when the title cannot be opened
     */
    private function probeTitle(DiscBackupObserved $backup, ResolvedDiscBackup $paths, array $title): array
    {
        try {
            $probe = $this->probe->probeDiscTitle($paths->inputPath, DiscTitle::fromKey($title['key']))->jsonSerialize();
        } catch (Throwable $failure) {
            $this->logger->warning('A disc title cannot be probed and is not offered for playback', [
                'backup_id' => $backup->backupId->toString(),
                'title' => $title['key'],
                'error' => $failure->getMessage(),
            ]);

            return [];
        }

        return $probe['videoStreamIndex'] === null ? [] : $probe;
    }

    /**
     * The disc's own title table gives the timeline; the probe gives the streams.
     *
     * @param array<string, mixed> $probe
     * @param DiscTitleMetadata $title
     */
    private function applyProbe(Video $video, array $probe, array $title): void
    {
        if ($probe === []) {
            $video->updateProbe([]);
            $video->updateMetadata(duration: (int) round($title['duration']));

            return;
        }
        $probe['duration'] = $title['duration'];
        $probe['chapters'] = array_map(
            static fn (array $chapter): array => ['start' => $chapter['start'], 'end' => $chapter['end'], 'title' => ''],
            $title['chapters'],
        );
        $video->updateProbe($probe);
        $video->updateMetadata(
            duration: (int) round($title['duration']),
            height: is_int($probe['height'] ?? null) ? $probe['height'] : null,
            width: is_int($probe['width'] ?? null) ? $probe['width'] : null,
            videoBitrate: is_int($probe['videoBitrate'] ?? null) ? $probe['videoBitrate'] : null,
            framerate: is_numeric($probe['framerate'] ?? null) ? (int) $probe['framerate'] : null,
        );
    }

    private function isPlayable(Uuid $videoId): bool
    {
        return isset($this->videos->findByUuid($videoId)?->getProbe()['videoStreamIndex']);
    }

    private function confirmed(Uuid $backupId): ?DiscBackupObserved
    {
        return $this->backups->findConfirmed([$backupId])[$backupId->toString()] ?? null;
    }

    /** @return DiscMetadata */
    private static function metadata(DiscBackupObserved $backup): array
    {
        return $backup->metadata ?? throw new InvalidArgumentException('A confirmed disc backup has metadata.');
    }

    /**
     * The feature is the longest linear title, ties going to the lowest number. A title the disc
     * reader marks non-linear, one that spans several program chains or whose cells loop or branch,
     * plays only part of its chapter table and is not chosen while a linear title exists. A title
     * table read before the reader marked linearity counts every title as linear.
     *
     * @param list<DiscTitleMetadata> $titles
     */
    public static function featureKey(array $titles): ?string
    {
        $linear = array_values(array_filter($titles, static fn (array $title): bool => $title['linear'] ?? true));
        $feature = null;
        foreach ($linear === [] ? $titles : $linear as $title) {
            if ($feature === null || $title['duration'] > $feature['duration']
                || ($title['duration'] === $feature['duration'] && $title['number'] < $feature['number'])) {
                $feature = $title;
            }
        }

        return $feature['key'] ?? null;
    }
}
