<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\Repository\MovieRepositoryInterface;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Domain\Service\VideoName\MovieNameParser;
use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use App\Catalog\Domain\ValueObject\VideoName\ExtraKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\ResolvedDiscBackup;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Port\VideoProbePortInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Binds every title of a confirmed disc backup to its own Video and places them on the movie of the
 * backup's folder: the feature title, the longest linear one with ties going to the lowest number,
 * as a version, and each other title that can play from start to end as an extra. A bonus disc's
 * feature, under half the length of the movie's longest version or disc feature from another source,
 * is an extra too. Every title stays bound for authored menus. Titles are probed outside the write
 * transaction, and only when their binding is new or was probed for another revision of the disc, or
 * when their last probe failed a day or more ago. A title whose probe fails is not playable; its
 * stored probe holds only the time of the failure. A DVD title shorter than a second holds only cells
 * under a second, which FFmpeg's DVD demuxer refuses as padding, so it is bound with an empty probe
 * and never probed.
 *
 * The write takes the backup's and its folder's import keys, then the rows of the backup's movie and
 * of every movie its titles are placed on, in ID order: an ingest that judges a movie's discs holds
 * that movie's row, so the discs of one movie in different folders are judged one after the other.
 *
 * @phpstan-import-type DiscMetadata from DiscBackupObserved
 * @phpstan-import-type DiscTitleMetadata from DiscBackupObserved
 */
final readonly class MovieDiscIngest
{
    /** A shorter title is a menu transition, a bumper or padding, not something to watch. */
    public const float EXTRA_MINIMUM_SECONDS = 30.0;

    /** A title whose probe failed is probed again this long after the failure, or when the disc changes. */
    public const int PROBE_RETRY_SECONDS = 86_400;

    /** Marks a backup's feature placement in its stored parse, also while a bonus disc lists it as an extra. */
    private const string DISC_FEATURE = 'discFeature';

    /** The key of the failure time a title whose probe failed stores in place of a probe. */
    private const string PROBE_FAILED_AT = 'probeFailedAt';

    private const string PROBE_FAILED_AT_FORMAT = 'Y-m-d\TH:i:s.uP';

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
        private ClockInterface $clock,
    ) {
    }

    /**
     * Acts on the backup's current observation, which may be newer than the message that asked.
     *
     * @return bool whether the feature title received a new version placement on a movie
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
        $probes = $this->probeDueTitles($backup, $paths, $revision);

        return $this->transaction->run(fn (): bool => $this->bind($backup, $paths, $revision, $probes));
    }

    /**
     * @param DiscBackupObserved $observed the observation the probes were taken from; its library and path never change
     * @param array<string, array<string, mixed>> $probes stored probes by title key; one without a video stream failed
     */
    private function bind(DiscBackupObserved $observed, ResolvedDiscBackup $paths, string $revision, array $probes): bool
    {
        $backupId = $observed->backupId;
        // The delete hold is taken before the import identities, in the order file imports take them.
        if ($this->mediaFiles->isHeldByDeleteForImport($observed->libraryId)) {
            return false;
        }
        $folder = $this->folder($observed);
        $this->placements->lockImportIdentities([
            'disc-backup:' . $backupId->toString(),
            'video-movie-folder:' . $observed->libraryId->toString() . ':' . $folder,
        ]);
        // Read under the keys: a newer scan that changed the disc while this one probed binds that revision itself.
        $backup = $this->confirmed($backupId);
        if ($backup === null || DiscSourceRevision::of(self::metadata($backup)) !== $revision) {
            return false;
        }

        $titles = self::metadata($backup)['titles'];
        $bound = $this->bindings->findBoundByBackup($backupId);
        $videoIds = $this->bindTitles($backupId, $paths, $revision, $titles, $bound, $probes);
        $feature = self::featureKey($titles);
        if ($feature === null) {
            return false;
        }
        // A title the disc no longer lists keeps its binding, and the placement it held goes.
        $titleVideos = array_map(static fn (BoundDiscTitle $title): Uuid => $title->binding->videoId, $bound) + $videoIds;
        [$placed, $movieId] = $this->lockMovies($backup, $folder, $titleVideos, $feature);
        $movie = ($movieId === null ? null : $this->movies->findByUuid($movieId)) ?? $this->createMovie($backup);
        $rivals = $this->rivals($movie, $titleVideos);
        // Whole seconds, as the rivals' Videos store them, so each disc is judged alike from either side.
        $featureSeconds = (int) round(array_column($titles, 'duration', 'key')[$feature]);
        $longest = max([$featureSeconds, ...array_column($rivals, 'seconds')]);
        $bonus = 2 * $featureSeconds < $longest;
        $extras = self::extraKeys($titles, $bonus ? null : $feature, self::playableKeys($titles, $bound, $probes));

        $created = $this->place($backup, $movie, $feature, $bonus, $titleVideos, $placed, array_fill_keys($extras, true));
        $this->judgeRivals($movie, $rivals, $longest);
        $this->placements->flush();

        return $created;
    }

    /**
     * Binds each title the disc lists to its Video. The titles that are new or probed again are
     * written together: one read for Videos their hashes already name, one flush, one binding write
     * for the bindings that are new or name another revision.
     *
     * @param list<DiscTitleMetadata> $titles
     * @param array<string, BoundDiscTitle> $bound the backup's bindings before this ingest, by title key
     * @param array<string, array<string, mixed>> $probes
     * @return array<string, Uuid> Video IDs by title key
     */
    private function bindTitles(Uuid $backupId, ResolvedDiscBackup $paths, string $revision, array $titles, array $bound, array $probes): array
    {
        $videoIds = [];
        $hashes = [];
        foreach ($titles as $title) {
            $key = $title['key'];
            if (isset($bound[$key])) {
                $videoIds[$key] = $bound[$key]->binding->videoId;
            }
            if (!isset($bound[$key]) || isset($probes[$key])) {
                $hashes[$key] = DiscTitleBinding::videoHash($backupId, DiscTitle::fromKey($key));
            }
        }
        $stored = $this->videos->findByHashes(array_values($hashes));
        $videos = [];
        $bindings = [];
        foreach ($titles as $title) {
            $hash = $hashes[$title['key']] ?? null;
            if ($hash === null) {
                continue;
            }
            $video = $stored[$hash] ?? Video::create(path: $paths->backupPath, hash: $hash, duration: (int) round($title['duration']));
            $this->applyProbe($video, $probes[$title['key']] ?? [], $title);
            $videos[] = $video;
            if (($bound[$title['key']] ?? null)?->binding->sourceRevision !== $revision) {
                $bindings[] = new DiscTitleBinding($video->getId(), $backupId, DiscTitle::fromKey($title['key']), $revision);
            }
            $videoIds[$title['key']] = $video->getId();
        }
        $this->videos->saveAll($videos);
        $this->bindings->saveAll($bindings);

        return $videoIds;
    }

    /**
     * @param list<DiscTitleMetadata> $titles
     * @param array<string, BoundDiscTitle> $bound
     * @param array<string, array<string, mixed>> $probes this ingest's probes, which replace the stored ones
     * @return array<string, true> the title keys whose probe found a video stream
     */
    private static function playableKeys(array $titles, array $bound, array $probes): array
    {
        $playable = [];
        foreach ($titles as $title) {
            $probe = $probes[$title['key']] ?? $bound[$title['key']]->probe ?? [];
            if (isset($probe['videoStreamIndex'])) {
                $playable[$title['key']] = true;
            }
        }

        return $playable;
    }

    /**
     * @param array<string, Uuid> $titleVideos by title key
     * @return array<string, VideoPlacement> the titles' placements in the library, by title key
     */
    private function placedTitles(Uuid $libraryId, array $titleVideos): array
    {
        $byVideo = $this->placements->findPlacementsByVideos($libraryId, array_values($titleVideos));
        $placed = [];
        foreach ($titleVideos as $key => $videoId) {
            if (isset($byVideo[$videoId->toString()])) {
                $placed[$key] = $byVideo[$videoId->toString()];
            }
        }

        return $placed;
    }

    /**
     * Locks the rows of the movie the backup belongs on and of every movie its titles are placed on,
     * in ID order, and reads the placements again under those locks until they name no other movie.
     * The movie the backup belongs on is the one a placement of the backup names, the feature's
     * first, else the movie of the backup's folder; null when neither exists.
     *
     * @param array<string, Uuid> $titleVideos every bound title, by title key
     * @return array{array<string, VideoPlacement>, Uuid|null} the titles' placements by title key, and that movie
     */
    private function lockMovies(DiscBackupObserved $backup, string $folder, array $titleVideos, string $feature): array
    {
        $locked = [];
        while (true) {
            $placed = $this->placedTitles($backup->libraryId, $titleVideos);
            $movieId = ($placed[$feature] ?? null)?->getMovieId();
            foreach ($placed as $placement) {
                $movieId ??= $placement->getMovieId();
            }
            $movieId ??= $this->movies->findByPlacementFolder($backup->libraryId, $folder)?->getId();
            $placedOn = array_map(static fn (VideoPlacement $placement): ?Uuid => $placement->getMovieId(), array_values($placed));
            $owners = [];
            foreach ([$movieId, ...$placedOn] as $owner) {
                if ($owner !== null && !isset($locked[$owner->toString()])) {
                    $owners[$owner->toString()] = $owner;
                }
            }
            if ($owners === []) {
                return [$placed, $movieId];
            }
            $this->movies->lockForImport(array_values($owners));
            $locked += $owners;
        }
    }

    /** The folder whose movie the backup belongs to; a backup at the library root is its own folder. */
    private function folder(DiscBackupObserved $backup): string
    {
        $name = $this->names->parse($backup->relativePath);

        return $name->folderPath !== '' ? $name->folderPath : $backup->relativePath;
    }

    /**
     * The movie's versions and disc features from other sources, with their stored length. A bonus
     * disc's feature is listed as an extra but still counts, so every disc feature of the movie is
     * judged against the same longest length whichever disc a scan reaches first. Read under the
     * movie's lock, so the lengths come from the database rather than from earlier loads.
     *
     * @param array<string, Uuid> $own this backup's title Videos
     * @return list<array{placement: VideoPlacement, seconds: int}>
     */
    private function rivals(Movie $movie, array $own): array
    {
        $ownIds = array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $own));
        $rivals = [];
        foreach ($this->placements->versionsAndFlaggedExtrasByMovie($movie->getId(), self::DISC_FEATURE) as $placement) {
            if (isset($ownIds[$placement->getVideoId()->toString()])) {
                continue;
            }
            $seconds = $this->videos->findFreshByUuid($placement->getVideoId())?->getDuration() ?? 0;
            $rivals[] = ['placement' => $placement, 'seconds' => $seconds];
        }

        return $rivals;
    }

    /**
     * Makes each other backup's feature a version or, under half the longest length, a bonus disc's
     * extra. An assigned placement keeps the kind an admin gave it.
     *
     * @param list<array{placement: VideoPlacement, seconds: int}> $rivals
     */
    private function judgeRivals(Movie $movie, array $rivals, int $longest): void
    {
        foreach ($rivals as ['placement' => $placement, 'seconds' => $seconds]) {
            if (!self::isDiscFeature($placement)) {
                continue;
            }
            $kind = 2 * $seconds < $longest ? ExtraKind::Other : $this->names->parse($placement->getRelativePath())->extraKind;
            if (($placement->getRawParse()['extraKind'] ?? null) === $kind?->value) {
                continue;
            }
            $placement->observe($placement->getRelativePath(), [...$placement->getRawParse(), 'extraKind' => $kind?->value]);
            $placement->applyParsedExtraKind($kind);
            $this->placements->savePlacement($placement);
            if ($placement->getExtraKind() === null) {
                $this->movies->addVideoForImport($movie->getId(), $placement->getVideoId());
            } else {
                $this->movies->removeVideoForImport($movie->getId(), $placement->getVideoId());
            }
        }
    }

    /**
     * A stored parse comes back from jsonb with its keys reordered, so a parse equal in content is
     * left alone rather than written again on every scan.
     *
     * @param array<string, mixed> $parse
     */
    private static function observe(VideoPlacement $placement, string $relativePath, array $parse): void
    {
        if ($placement->getRelativePath() !== $relativePath || self::keySorted($placement->getRawParse()) !== self::keySorted($parse)) {
            $placement->observe($relativePath, $parse);
        }
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function keySorted(array $value): array
    {
        ksort($value);

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::keySorted($item) : $item, $value);
    }

    private static function isDiscFeature(VideoPlacement $placement): bool
    {
        return ($placement->getRawParse()[self::DISC_FEATURE] ?? false) === true;
    }

    /**
     * Places the feature as a version, unless the backup is a bonus disc, and the extra titles as
     * extras of the movie. Any other title of the backup leaves the movie, so the backup stays at
     * most one version. A title that stays an extra keeps its placement, and with it the public ID
     * its playback names.
     *
     * @param array<string, Uuid> $titleVideos every bound title, by title key
     * @param array<string, VideoPlacement> $placed the titles' placements, by title key
     * @param array<string, true> $extras the title keys to list as extras
     * @return bool whether the feature received a new version placement
     */
    private function place(
        DiscBackupObserved $backup,
        Movie $movie,
        string $feature,
        bool $bonus,
        array $titleVideos,
        array $placed,
        array $extras,
    ): bool {
        $libraryId = $backup->libraryId;
        $name = $this->names->parse($backup->relativePath);
        $placement = $bonus ? null : ($placed[$feature] ?? null);
        $others = $bonus ? $placed : array_diff_key($placed, [$feature => true]);

        // A version among the other titles' placements is a former feature; a new feature takes over its assignment.
        $former = array_find($others, static fn (VideoPlacement $other): bool => $other->getExtraKind() === null);
        $removed = false;
        foreach ($others as $key => $other) {
            if (isset($extras[$key]) && $other->getMovieId()?->equals($movie->getId()) === true) {
                continue;
            }
            if ($other->getMovieId() !== null) {
                $this->movies->removeVideoForImport($other->getMovieId(), $other->getVideoId());
            }
            $this->placements->removePlacement($other);
            unset($others[$key]);
            $removed = true;
        }
        if ($removed) {
            // Doctrine inserts before it deletes, and a title moving to another movie is placed again.
            $this->placements->flush();
        }

        $created = !$bonus && $placement === null;
        if (!$bonus) {
            $featureParse = [...$name->jsonSerialize(), self::DISC_FEATURE => true];
            if ($placement === null) {
                $placement = VideoPlacement::create(
                    $libraryId,
                    $titleVideos[$feature],
                    $backup->relativePath,
                    $featureParse,
                    movieId: $movie->getId(),
                    extraKind: $name->extraKind,
                );
                if ($former !== null) {
                    $placement->copyAssignmentFrom($former);
                }
            } else {
                self::observe($placement, $backup->relativePath, $featureParse);
                $placement->applyParsedExtraKind($name->extraKind);
            }
            $this->placements->savePlacement($placement);
            if ($placement->getExtraKind() === null) {
                $this->movies->addVideoForImport($movie->getId(), $titleVideos[$feature]);
            } else {
                $this->movies->removeVideoForImport($movie->getId(), $titleVideos[$feature]);
            }
        }
        // The stored parse names the kind, so an assignment reset returns the title to the extras.
        $extraParse = [...$name->jsonSerialize(), 'extraKind' => ExtraKind::Other->value];
        foreach (array_keys($extras) as $key) {
            $parse = $key === $feature ? [...$extraParse, self::DISC_FEATURE => true] : $extraParse;
            $extra = $others[$key] ?? VideoPlacement::create(
                $libraryId,
                $titleVideos[$key],
                $backup->relativePath,
                $parse,
                movieId: $movie->getId(),
                extraKind: ExtraKind::Other,
            );
            $wasVersion = isset($others[$key]) && $extra->getExtraKind() === null;
            self::observe($extra, $backup->relativePath, $parse);
            $extra->applyParsedExtraKind(ExtraKind::Other);
            $this->placements->savePlacement($extra);
            if ($wasVersion) {
                $this->movies->removeVideoForImport($movie->getId(), $extra->getVideoId());
            }
        }

        return $created;
    }

    private function createMovie(DiscBackupObserved $backup): Movie
    {
        $name = $this->names->parse($backup->relativePath);
        // A disc folder at the library root has no folder of its own to name the movie.
        $movie = Movie::create($backup->libraryId, trim($name->title) !== '' ? $name->title : $backup->relativePath, $name->year);
        $this->movies->persist($movie);
        $this->movies->flush();

        return $movie;
    }

    /** @return array<string, array<string, mixed>> */
    private function probeDueTitles(DiscBackupObserved $backup, ResolvedDiscBackup $paths, string $revision): array
    {
        $bound = $this->bindings->findBoundByBackup($backup->backupId);
        $metadata = self::metadata($backup);
        $probes = [];
        foreach ($metadata['titles'] as $title) {
            $stored = $bound[$title['key']] ?? null;
            $padding = $metadata['format'] === 'dvd' && $title['duration'] < 1.0;
            if ($stored !== null && $stored->binding->sourceRevision === $revision && ($padding || !$this->isProbeDue($stored->probe))) {
                continue;
            }
            $probes[$title['key']] = $padding ? [] : $this->probeTitle($backup, $paths, $title);
        }

        return $probes;
    }

    /**
     * A usable probe is not due again for its revision. A failed one is due a day after the failure,
     * and at once when it records no failure time.
     *
     * @param array<string, mixed> $probe
     */
    private function isProbeDue(array $probe): bool
    {
        if (isset($probe['videoStreamIndex'])) {
            return false;
        }
        $failedAt = $probe[self::PROBE_FAILED_AT] ?? null;
        $failed = is_string($failedAt) ? DateTimeImmutable::createFromFormat(self::PROBE_FAILED_AT_FORMAT, $failedAt) : false;

        return $failed === false
            || $this->clock->now()->getTimestamp() - $failed->getTimestamp() >= self::PROBE_RETRY_SECONDS;
    }

    /**
     * @param DiscTitleMetadata $title
     * @return array<string, mixed> the stored probe; for a title that cannot be opened, the time of the failure alone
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
            $probe = [];
        }

        return isset($probe['videoStreamIndex'])
            ? $probe
            : [self::PROBE_FAILED_AT => $this->clock->now()->format(self::PROBE_FAILED_AT_FORMAT)];
    }

    /**
     * The disc's own title table gives the timeline; the probe gives the streams.
     *
     * @param array<string, mixed> $probe
     * @param DiscTitleMetadata $title
     */
    private function applyProbe(Video $video, array $probe, array $title): void
    {
        if (!isset($probe['videoStreamIndex'])) {
            $video->updateProbe($probe);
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

    /**
     * The titles listed as extras: every title but the version's feature that lasts at least
     * {@see self::EXTRA_MINIMUM_SECONDS} in whole seconds (a 29.997 s title counts as 30), is
     * linear, and has a video stream. A non-linear title plays
     * only part of its chapter table through FFmpeg, such as a few seconds of a gallery, so it stays
     * reachable through the disc's menu alone.
     *
     * @param list<DiscTitleMetadata> $titles
     * @param string|null $feature the title the movie lists as a version; null for a bonus disc
     * @param array<string, true> $playable the title keys whose probe found a video stream
     * @return list<string> title keys, in the disc's order
     */
    public static function extraKeys(array $titles, ?string $feature, array $playable): array
    {
        $extras = array_filter(
            $titles,
            static fn (array $title): bool => $title['key'] !== $feature
                && round($title['duration']) >= self::EXTRA_MINIMUM_SECONDS
                && ($title['linear'] ?? true)
                && isset($playable[$title['key']]),
        );

        return array_column($extras, 'key');
    }
}
