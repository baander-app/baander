<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler;

use App\Catalog\Application\Port\AlbumMatchRequestInterface;
use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistIdentity;
use App\Catalog\Application\Port\ArtistIdentityResolverInterface;
use App\Catalog\Application\Port\ArtistResolution;
use App\Catalog\Application\Port\ArtistSyncRequestInterface;
use App\Catalog\Application\Port\GenrePortInterface;
use App\Catalog\Application\Port\IdentifiedArtist;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Application\Service\FilePlace;
use App\Catalog\Application\Service\MovieFileIngest;
use App\Catalog\Application\Service\TitledFiles;
use App\Catalog\Application\Service\TvLibraryIngest;
use App\Catalog\Application\Service\VideoFileIngest;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\ValueObject\AlbumType;
use App\Catalog\Domain\ValueObject\ArtistRole;
use App\Catalog\Domain\ValueObject\MatchedSongField;
use App\Catalog\Domain\ValueObject\MusicbrainzId;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\LibraryMediaFileVerdict;
use App\Lyrics\Application\Port\LyricsFetchRequestInterface;
use App\Metadata\Application\Command\ExtractAlbumCoverCommand;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\TextFileDecoder;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Transcode\Application\DTO\AudioProbeResult;
use App\Transcode\Application\Exception\UnsupportedMediaContainerException;
use App\Transcode\Application\Port\AudioProbePortInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * @phpstan-type TaggedCredit array{identity: ArtistIdentity, creditedName: string}
 * @phpstan-type SongCredit array{identity: ArtistIdentity, creditedName: string, featured: list<ArtistIdentity>}
 * @phpstan-type TagFields array{title: string, track: int|null, disc: int|null, year: int|null, comment: string|null}
 * @phpstan-type FileTags array{fields: TagFields, tagged: list<MatchedSongField>, credit: SongCredit|null, albumArtist: TaggedCredit|null, genres: list<string>}
 * @phpstan-type Retag array{fields: TagFields, tagged: list<MatchedSongField>, probe: AudioProbeResult, keepsCredits?: bool}
 * @phpstan-type PreparedSong array{file: DiscoveredFile, song: Song, credit: SongCredit|null, albumArtist: TaggedCredit|null, genres: list<string>, known: bool, previousPath?: string, probe?: AudioProbeResult|null, retag?: Retag, lyrics?: string|null, repaired?: bool}
 */
final class FilesDiscoveredHandler
{
    private const int BATCH_SIZE = 50;

    /** How long an import waits before asking again whether a delete with files still holds its library. */
    private const int HELD_LIBRARY_RETRY_DELAY_MS = 30_000;

    /** The largest `.lrc` sidecar an import reads as a song's lyrics. */
    private const int LYRICS_SIDECAR_BYTES = 1_048_576;

    private readonly TitledFiles $titledFiles;

    public function __construct(
        private readonly AlbumPortInterface $albumService,
        private readonly GenrePortInterface $genreService,
        private readonly SongPortInterface $songService,
        private readonly MovieFileIngest $movieFileIngest,
        private readonly VideoFileIngest $videoFileIngest,
        private readonly MetadataContentReaderPortInterface $metadataReader,
        private readonly MessageBusInterface $messageBus,
        private readonly LyricsFetchRequestInterface $lyricsFetch,
        private readonly AlbumMatchRequestInterface $albumMatches,
        private readonly LoggerInterface $logger,
        private readonly LibraryMediaFilesInterface $mediaFiles,
        private readonly TransactionPortInterface $transaction,
        private readonly AudioProbePortInterface $audioProbe,
        private readonly ArtistIdentityResolverInterface $artistIdentities,
        private readonly ArtistSyncRequestInterface $artistSyncs,
        private readonly TvLibraryIngest $tvLibraryIngest,
        private readonly VideoMatchRequestInterface $videoMatches,
    ) {
        $this->titledFiles = new TitledFiles($songService, $videoFileIngest);
    }

    #[AsMessageHandler(sign: true)]
    public function __invoke(FilesDiscovered $message): void
    {
        // A delete with files that holds the library may be about to unlink some of these files,
        // and a song imported from one now would stay in the catalog without its file. Wait for
        // the delete to end. Each write checks again, for a delete that claims the library later.
        if ($this->mediaFiles->isHeldByDelete($message->libraryId)) {
            $this->requeueWhileHeld($message);

            return;
        }

        // Files deleted since the scan found them become no song, video or album.
        [$files, $failures] = $this->presentFiles($message);
        if ($files !== []) {
            match ($message->libraryType) {
                'music' => $this->processMusicFiles($message, $files),
                'movie', 'tv_show' => $this->processVideoFiles($message, $files),
                default => throw new RuntimeException(sprintf('Unknown library type: %s', $message->libraryType)),
            };
        }
        if ($failures !== []) {
            throw new RuntimeException($this->buildFailureMessage($failures));
        }
    }

    /**
     * Reads the metadata of each batch of files first, then writes the batch's songs, artist
     * credits and genres in one transaction during which no delete with files can claim the
     * library. When a delete claimed it before that transaction, the import stops and the files
     * whose songs no transaction committed go back to the queue, as a held import does. Once a batch
     * committed, its songs' lyrics are requested and, while automatic matching is on, the fill of
     * each artist the batch created with a MusicBrainz ID or gave its ID is queued. After the
     * last batch, and before the import requeues or reports a failed file, each album the message
     * touched is given an artist credit when it has none, and then asked for an automatic
     * MusicBrainz match.
     *
     * A file whose content a stored song holds repairs that song instead of becoming a new one, and
     * the song stays in the album it is stored in. A file with content no song holds, at the path of
     * a stored song, was retagged: it updates that song, which also stays in its album. An album is
     * resolved, or created, only for new songs, so a rescan after an album was renamed or merged, or
     * a retagged file, creates no album.
     *
     * @param list<DiscoveredFile> $files the message's files that still exist
     */
    private function processMusicFiles(FilesDiscovered $message, array $files): void
    {
        $libraryId = $message->libraryId;
        $failures = [];
        // Committed songs without sidecar lyrics, waiting for a successful lyrics request.
        $songsAwaitingLyrics = [];
        /** @var array<string, true> $committedPaths */
        $committedPaths = [];

        $audioFiles = array_filter($files, static fn(DiscoveredFile $file): bool => $file->isAudio()) |> array_values(...);
        // What each file becomes: a repair of the stored song its content belongs to; else an update
        // of the song stored at its path; else a new song in the album its tags name.
        $targets = $this->knownSongs($audioFiles);
        $retagged = $this->retaggedSongs(
            $libraryId,
            array_filter(
                $audioFiles,
                static fn(DiscoveredFile $file): bool => !isset($targets[$file->absolutePath]),
            ) |> array_values(...),
        );
        $targets += $retagged;
        $newFiles = array_filter(
            $audioFiles,
            static fn(DiscoveredFile $file): bool => !isset($targets[$file->absolutePath]),
        ) |> array_values(...);
        $album = null;
        if ($newFiles !== []) {
            $resolved = $this->resolveAlbum($libraryId, $message->directory, $newFiles);
            if ($resolved === null) {
                $this->requeueWhileHeld($message);

                return;
            }
            [$album] = $resolved;
        }
        // resolveAlbum() keeps only the new files that are still current. Without an album, the
        // message imports no new song.
        if ($album !== null) {
            foreach ($newFiles as $file) {
                $targets[$file->absolutePath] = $album;
            }
        }
        $audioFiles = array_filter(
            $audioFiles,
            static fn(DiscoveredFile $file): bool => isset($targets[$file->absolutePath]),
        ) |> array_values(...);

        // The albums the message touched, and the album-artist credit of each file whose tags were
        // read, by album and path.
        $albumIds = $album === null ? [] : [$album->getId()->toString() => $album->getId()];
        $albumArtists = [];
        $heldRemainder = null;
        foreach (array_chunk($audioFiles, self::BATCH_SIZE) as $batch) {
            $songs = [];
            $refused = [];
            foreach ($this->currentFiles($libraryId, $batch) as $file) {
                try {
                    $target = $targets[$file->absolutePath];
                    $song = match (true) {
                        isset($retagged[$file->absolutePath]) => $this->readRetaggedSong(
                            $libraryId,
                            $retagged[$file->absolutePath],
                            $file,
                        ),
                        $target instanceof Song => $this->readKnownSong($libraryId, $target, $file),
                        default => $this->readNewSong($target, $file),
                    };
                    if ($song !== null) {
                        $songs[] = $song;
                        $songAlbum = $song['song']->getAlbumId();
                        $albumIds[$songAlbum->toString()] = $songAlbum;
                        $albumArtists[$songAlbum->toString()][$file->absolutePath] = $song['albumArtist'];
                    }
                } catch (UnsupportedMediaContainerException $e) {
                    $refused[] = $file->absolutePath;
                    $failures[] = $this->fileFailed($file, $e);
                } catch (\Throwable $e) {
                    $failures[] = $this->fileFailed($file, $e);
                }
            }
            $this->markRefusedUnavailable($libraryId, $refused);
            if ($songs === []) {
                continue;
            }

            $committed = $this->writeSongs($libraryId, $songs, $failures);
            if ($committed === null) {
                // A delete with files claimed the library since the import began. The songs
                // committed so far stay, and the requeued import carries the other files only.
                $heldRemainder = new FilesDiscovered(
                    $libraryId,
                    $message->libraryType,
                    $message->directory,
                    array_filter(
                        $audioFiles,
                        static fn(DiscoveredFile $file): bool => !isset($committedPaths[$file->absolutePath]),
                    ) |> array_values(...),
                );
                break;
            }

            [$written, $identified] = $committed;
            foreach ($written as $song) {
                $committedPaths[$song['song']->getPath()] = true;
                // A known song is fetched for once it gained a primary credit or a length.
                $fetchable = !$song['known'] || ($song['repaired'] ?? false);
                if ($fetchable && ($song['song']->getLyrics() ?? '') === '') {
                    $songsAwaitingLyrics[] = $song['song']->getId();
                }
            }
            // A retry finds these songs credited and measured already and requests no lyrics for
            // them, and finds these artists holding their IDs, so request the lyrics and the
            // artists' fills now, before a later batch can fail or a failed file is reported.
            $this->requestLyricsFetch($songsAwaitingLyrics);
            $this->artistSyncs->requestAfterImport(...$identified);
        }

        // A message may carry only part of an album, such as one disc, so each credit is decided
        // from the songs committed so far.
        foreach ($albumIds as $key => $albumId) {
            $this->creditAlbum($libraryId, $albumId, $albumArtists[$key] ?? []);
        }
        array_values($albumIds) |> $this->requestAlbumMatches(...);

        if ($heldRemainder !== null || $failures !== []) {
            $this->recordImports($libraryId, array_filter(
                $audioFiles,
                static fn(DiscoveredFile $file): bool => isset($committedPaths[$file->absolutePath]),
            ));
        }
        if ($heldRemainder !== null) {
            $this->requeueWhileHeld($heldRemainder);

            return;
        }

        if ($failures !== []) {
            throw new RuntimeException($this->buildFailureMessage($failures));
        }

        // A consumer can run immediately after dispatch. Commit songs first, and
        // retry cover dispatch even when an earlier delivery created the album.
        foreach ($albumIds as $albumId) {
            $touched = $album !== null && $album->getId()->equals($albumId) ? $album : $this->albumService->findByUuid($albumId);
            if ($touched !== null && $touched->getCoverImageId() === null) {
                $this->dispatchCoverExtraction($touched);
            }
        }
        $this->recordImports($libraryId, $files);
    }

    /**
     * The stored song whose content each file carries, by path: one with the file's hash, whatever
     * album the song is in now. A file whose hash no song holds is absent, to become a new song.
     *
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, Song>
     */
    private function knownSongs(array $files): array
    {
        $known = [];
        foreach ($files as $file) {
            $song = $this->songService->findByHash($file->hash);
            if ($song !== null) {
                $known[$file->absolutePath] = $song;
            }
        }

        return $known;
    }

    /**
     * The stored song at the path of each file whose content no song holds, by path. Such a file was
     * retagged, or its content changed otherwise, and updates that song. A song whose file was marked
     * unavailable counts as well: availability is decided by path, so a second song at the path
     * would count as available too.
     *
     * @param list<DiscoveredFile> $files files whose hash no song holds
     *
     * @return array<string, Song>
     */
    private function retaggedSongs(Uuid $libraryId, array $files): array
    {
        if ($files === []) {
            return [];
        }

        return $this->songService->findByPathsInLibrary(
            $libraryId,
            array_map(
                static fn(DiscoveredFile $file): string => $file->absolutePath,
                $files,
            ),
        );
    }

    /**
     * Reads a known song's file outside any transaction, so the song can be repaired from it: its tags,
     * its audio and the lyrics beside it. A file in another directory than the song's file is left alone, unless
     * it is that file and only the name of its directory changed. A probe that fails is logged and leaves the
     * song's length and technical fields as they are.
     *
     * @return PreparedSong|null
     */
    private function readKnownSong(Uuid $libraryId, Song $stored, DiscoveredFile $file): ?array
    {
        $renamed = $stored->getPath() !== $file->absolutePath;
        if ($renamed && dirname($stored->getPath()) !== dirname($file->absolutePath)
            && !$this->mediaFiles->answersToOldName($libraryId, $stored->getPath(), $file->absolutePath)) {
            return null;
        }

        $metadata = $this->metadataReader->readMetadata($this->place($libraryId, $file->absolutePath));
        $song = [
            'file' => $file,
            'song' => $stored,
            'credit' => $metadata === null ? null : $this->songCredit(
                $metadata->getArtists(),
                $metadata->getIndividualArtists(),
                $metadata->getMbArtistIds(),
            ),
            'albumArtist' => $metadata === null ? null : $this->taggedCredit(
                $metadata->getAlbumArtists(),
                $metadata->getMbAlbumArtistIds(),
            ),
            'genres' => [],
            'known' => true,
            'probe' => $this->probeKnownFile($libraryId, $file),
            'lyrics' => $this->findLyricsFile($libraryId, $file->absolutePath),
        ];
        if ($renamed) {
            $song['previousPath'] = $stored->getPath();
        }

        return $song;
    }

    private function probeKnownFile(Uuid $libraryId, DiscoveredFile $file): ?AudioProbeResult
    {
        try {
            return $this->audioProbe->probeAudio($this->place($libraryId, $file->absolutePath));
        } catch (UnsupportedMediaContainerException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->warning('Could not probe a known file; its song keeps its stored length.', [
                'path' => $file->absolutePath,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Reads a retagged file outside any transaction, so the song stored at its path can be updated
     * from it: its tag fields, the credit its tags give, and its audio. A file without readable
     * metadata is left alone, as a new file is. A probe that fails fails the file and leaves the song
     * as it is, since its hash would otherwise change while its technical fields still describe the
     * old content.
     *
     * @return PreparedSong|null
     */
    private function readRetaggedSong(Uuid $libraryId, Song $stored, DiscoveredFile $file): ?array
    {
        $tags = $this->readTags($libraryId, $file);
        if ($tags === null) {
            return null;
        }

        return [
            'file' => $file,
            'song' => $stored,
            'credit' => $tags['credit'],
            'albumArtist' => $tags['albumArtist'],
            'genres' => [],
            'known' => true,
            'retag' => [
                'fields' => $tags['fields'],
                'tagged' => $tags['tagged'],
                'probe' => $this->audioProbe->probeAudio($this->place($libraryId, $file->absolutePath)),
            ],
            'lyrics' => $this->findLyricsFile($libraryId, $file->absolutePath),
        ];
    }

    /** @return PreparedSong|null a new song, with the album-artist credit its tags give */
    private function readNewSong(Album $album, DiscoveredFile $file): ?array
    {
        $libraryId = $album->getLibraryId();
        $tags = $this->readTags($libraryId, $file);
        if ($tags === null) {
            return null;
        }

        $fields = $tags['fields'];
        $probe = $this->audioProbe->probeAudio($this->place($libraryId, $file->absolutePath));
        $song = Song::create(
            album: $album->getId(),
            title: $fields['title'],
            path: $file->absolutePath,
            size: $file->size,
            mimeType: $this->detectMimeType($file->extension),
            length: $probe->length(),
            track: $fields['track'],
            disc: $fields['disc'],
            year: $fields['year'],
            comment: $fields['comment'],
            hash: $file->hash,
            bitrate: $probe->bitrate,
            sampleRate: $probe->sampleRate,
            channels: $probe->channels,
            codec: $probe->codec,
            containerFormat: $probe->containerFormat,
            streamIndex: $probe->streamIndex,
        );
        $song->takeLyricsFile($this->findLyricsFile($libraryId, $file->absolutePath));

        return [
            'file' => $file,
            'song' => $song,
            'credit' => $tags['credit'],
            'albumArtist' => $tags['albumArtist'],
            'genres' => $tags['genres'],
            'known' => false,
        ];
    }

    /**
     * What a file's tags give its song, or null when the file has no readable metadata: the song
     * fields, with the title falling back to the file name and the track number to the one the file
     * name starts with; which of those fields the tags carry themselves; the song's and the album's
     * tagged credits; and the genres.
     *
     * @return FileTags|null
     */
    private function readTags(Uuid $libraryId, DiscoveredFile $file): ?array
    {
        $metadata = $this->metadataReader->readMetadata($this->place($libraryId, $file->absolutePath));
        if ($metadata === null) {
            $this->logger->warning('No metadata for file', ['path' => $file->absolutePath]);

            return null;
        }

        $title = $metadata->getTitle() ?? '';

        return [
            'fields' => [
                'title' => trim($title) === '' ? pathinfo($file->absolutePath, PATHINFO_FILENAME) : $title,
                'track' => $metadata->getTrackNumber() ?? $this->extractTrackNumberFromFilename($file->absolutePath),
                'disc' => $metadata->getDiscNumber(),
                'year' => $metadata->getYear(),
                'comment' => $metadata->getComment(),
            ],
            'tagged' => self::taggedFields(
                $title,
                $metadata->getTrackNumber(),
                $metadata->getDiscNumber(),
                $metadata->getYear(),
            ),
            'credit' => $this->songCredit(
                $metadata->getArtists(),
                $metadata->getIndividualArtists(),
                $metadata->getMbArtistIds(),
            ),
            'albumArtist' => $this->taggedCredit($metadata->getAlbumArtists(), $metadata->getMbAlbumArtistIds()),
            'genres' => array_filter(
                array_map(trim(...), $metadata->getGenre()),
                static fn(string $genre): bool => $genre !== '',
            ) |> array_values(...),
        ];
    }

    /**
     * The song fields a file's tags carry themselves: a title that is not blank, a track number, a
     * disc number and a year. A title or track number read from the file name is not among them.
     *
     * @return list<MatchedSongField>
     */
    private static function taggedFields(string $title, ?int $track, ?int $disc, ?int $year): array
    {
        return [
            MatchedSongField::Title->value => trim($title) !== '',
            MatchedSongField::Track->value => $track !== null,
            MatchedSongField::Disc->value => $disc !== null,
            MatchedSongField::Year->value => $year !== null,
        ]
            |> array_filter(...)
            |> array_keys(...)
            |> (static fn(array $fields): array => array_map(MatchedSongField::from(...), $fields));
    }

    /**
     * The credits a file's artist tags give its song. When the file names its artists one by one,
     * in its individual-artists values or else its artist values, and gives exactly one valid
     * MusicBrainz ID per name, each name is credited by the ID in the same position: the first as
     * primary under the artist values joined with "; ", every other one as featured under its own
     * name. Any other file gives the one primary credit of {@see taggedCredit()}. Null when the file
     * has no artist value.
     *
     * @param list<string> $artists           every artist value, in tag order
     * @param list<string> $individualArtists each artist named on its own, in tag order
     * @param list<string> $musicbrainzIds    every MusicBrainz artist ID the file gives, in tag order
     *
     * @return SongCredit|null
     */
    private function songCredit(array $artists, array $individualArtists, array $musicbrainzIds): ?array
    {
        $credit = $this->taggedCredit($artists, $musicbrainzIds);
        if ($credit === null) {
            return null;
        }

        $names = self::names($individualArtists) ?: self::names($artists);
        $ids = self::validIds($musicbrainzIds);
        if (count($names) !== count($ids)) {
            return [...$credit, 'featured' => []];
        }

        $identities = array_map(
            static fn(string $name, MusicbrainzId $id): ArtistIdentity => new ArtistIdentity($name, [$id->toString()]),
            $names,
            $ids,
        );

        return [
            'identity' => array_shift($identities),
            'creditedName' => $credit['creditedName'],
            'featured' => $identities,
        ];
    }

    /**
     * The credit a file's artist values give its song, or its album-artist values give its album:
     * the first value names the artist, and the credited name joins every value with "; ". A single
     * value such as "Artist A, Artist B" stays whole. Null when the file names no artist.
     *
     * @param list<string> $artists        every artist value, in tag order
     * @param list<string> $musicbrainzIds every MusicBrainz ID the file gives for those artists
     *
     * @return TaggedCredit|null
     */
    private function taggedCredit(array $artists, array $musicbrainzIds): ?array
    {
        $names = self::names($artists);
        if ($names === []) {
            return null;
        }

        return [
            'identity' => new ArtistIdentity($names[0], $musicbrainzIds),
            'creditedName' => implode('; ', $names),
        ];
    }

    /**
     * The tagged names without NUL bytes or surrounding whitespace, blank ones left out.
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function names(array $values): array
    {
        $names = array_map(static fn(string $value): string => str_replace("\0", '', $value) |> trim(...), $values);

        return array_filter($names, static fn(string $name): bool => $name !== '') |> array_values(...);
    }

    /**
     * The valid MusicBrainz IDs among the tagged ones, in tag order, an ID repeated in another letter
     * case counted once, as {@see ArtistIdentity} counts them: an ID's text is its lowercase form.
     *
     * @param list<string> $values
     *
     * @return list<MusicbrainzId>
     */
    private static function validIds(array $values): array
    {
        return array_map(MusicbrainzId::tryFromString(...), $values)
            |> array_filter(...)
            |> array_unique(...)
            |> array_values(...);
    }

    /**
     * Gives the album an artist credit when it has none: from the first album-artist tag among the
     * album's files in the message, in path order, else among the files of the album's stored songs,
     * else to the artist every song of the album is credited to. The album service decides under a
     * lock on the album, so the tags are read before it is called.
     *
     * @param array<string, TaggedCredit|null> $albumArtists the album-artist credit of each of the album's message files whose tags were read, by path
     */
    private function creditAlbum(Uuid $libraryId, Uuid $albumId, array $albumArtists): void
    {
        if ($this->albumService->getArtistNamesForAlbum($albumId) !== []) {
            return;
        }

        ksort($albumArtists, SORT_STRING);
        $albumArtist = array_find($albumArtists, static fn(?array $credit): bool => $credit !== null)
            ?? $this->storedAlbumArtist($libraryId, $albumId, $albumArtists);
        $this->albumService->creditArtistIfUncredited(
            $albumId,
            $albumArtist['identity'] ?? null,
            $albumArtist['creditedName'] ?? null,
        );
    }

    /**
     * The album-artist credit of the first file, in path order, among the album's stored songs that
     * carries one. Files whose tags the message has read already are skipped.
     *
     * @param array<string, mixed> $read the paths whose tags were read already, as keys
     *
     * @return TaggedCredit|null
     */
    private function storedAlbumArtist(Uuid $libraryId, Uuid $albumId, array $read): ?array
    {
        $paths = array_map(
            static fn(Song $song): string => $song->getPath(),
            $this->songService->findByAlbumSortedByTrack($albumId),
        );
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            if (array_key_exists($path, $read)) {
                continue;
            }
            $metadata = $this->metadataReader->readMetadata($this->place($libraryId, $path));
            $credit = $metadata === null ? null : $this->taggedCredit(
                $metadata->getAlbumArtists(),
                $metadata->getMbAlbumArtistIds(),
            );
            if ($credit !== null) {
                return $credit;
            }
        }

        return null;
    }

    /**
     * Writes the songs and their links in one transaction, unless a delete with files holds the
     * library. The transaction first reads each known song again and keeps the tagged credit only of a
     * song without any artist credit or with a retagged file. When the batch holds retagged songs, it
     * then locks every artist and genre the batch may write and the rows of those songs, and reads
     * them again. Then it resolves the artists and genres it writes, and writes. Several copies of one
     * song's file in the batch repair that song once, from the first copy. A song that fails is added
     * to $failures and the others are written; a failed statement fails the transaction and with it
     * the message.
     *
     * @param list<PreparedSong>                       $songs
     * @param list<array{path: string, error: string}> $failures
     *
     * @return array{list<PreparedSong>, list<IdentifiedArtist>}|null the songs the transaction committed and the artists it
     *                                                                created with a MusicBrainz ID or gave one; null when a
     *                                                                delete holds the library and nothing was written
     */
    private function writeSongs(Uuid $libraryId, array $songs, array &$failures): ?array
    {
        $songFailures = [];
        $committed = $this->transaction->run(function () use ($libraryId, $songs, &$songFailures): ?array {
            if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                return null;
            }

            $hashes = $this->mediaFiles->lockAvailableHashesByPathsForImport($libraryId, array_map(
                static fn(array $song): string => $song['file']->absolutePath,
                $songs,
            ));
            $current = [];
            foreach ($songs as $song) {
                if (($hashes[$song['file']->absolutePath] ?? null) !== $song['file']->hash) {
                    continue;
                }
                try {
                    $prepared = match (true) {
                        // Read again once its row is locked.
                        isset($song['retag']) => $song,
                        $song['known'] => $this->freshKnownSong($libraryId, $song),
                        default => $song,
                    };
                    // A later copy of a song's file is left alone, as a copy in a later batch is.
                    $songId = $prepared === null ? null : $prepared['song']->getId()->toString();
                    if ($songId !== null && !isset($current[$songId])) {
                        $current[$songId] = $prepared;
                    }
                } catch (\Throwable $e) {
                    $songFailures[] = $this->fileFailed($song['file'], $e);
                }
            }
            $current = $this->withTagCreditsOfUncreditedSongsOnly(array_values($current));
            $current = $this->withRetaggedSongsLocked($current, $songFailures);
            // Artist keys sort before genre keys, so the artists are locked first.
            $artists = $this->resolveArtists($current);
            $artistIds = $artists->artistIds;
            // Read again under the artist locks: an import of the same file that held them first may
            // have credited a known song since.
            $current = $this->withTagCreditsOfUncreditedSongsOnly($current);
            $genreIds = $this->findOrCreateGenres($current);
            $written = [];
            foreach ($current as $song) {
                try {
                    if (isset($song['retag'])) {
                        $song['repaired'] = $this->retagSong($song, $song['retag'], $artistIds);
                    } elseif ($song['known']) {
                        $song['repaired'] = $this->repairSong($song, $artistIds);
                    } else {
                        $this->writeSong(
                            $song['song'],
                            $song['credit'],
                            $artistIds,
                            array_map(
                                static fn(string $name): Uuid => $genreIds[$name],
                                $song['genres'],
                            ),
                        );
                    }
                    $written[] = $song;
                } catch (\Throwable $e) {
                    $songFailures[] = $this->fileFailed($song['file'], $e);
                }
            }

            $this->songService->flush();
            $this->genreService->flush();

            return [$written, $artists->identified];
        });
        array_push($failures, ...$songFailures);

        return $committed;
    }

    /**
     * The known song as the database holds it now, or null when it changed since its file was read.
     * A renamed file moves its song only when the song is still in the same album at the old path,
     * nothing bears the old name any more and the new path lies inside the library root.
     *
     * @param PreparedSong $song
     *
     * @return PreparedSong|null
     */
    private function freshKnownSong(Uuid $libraryId, array $song): ?array
    {
        $fresh = $this->songService->findFreshByUuid($song['song']->getId());
        if ($fresh === null || $fresh->getHash() !== $song['file']->hash) {
            return null;
        }
        $previousPath = $song['previousPath'] ?? null;
        $unchanged = $previousPath === null
            ? $fresh->getPath() === $song['file']->absolutePath
            : $fresh->getPath() === $previousPath && $fresh->getAlbumId()->equals($song['song']->getAlbumId())
                && $this->canMoveSource($libraryId, $previousPath, $song['file']);
        if (!$unchanged) {
            return null;
        }
        $song['song'] = $fresh;

        return $song;
    }

    /**
     * Locks what the batch's retags decide on, in the order every catalog writer takes its locks:
     * first every artist and genre the batch may find or create, then the retagged songs' rows in ID
     * order. Then reads each retagged song again as committed meanwhile and keeps the credits a match
     * gave it where its tags allow. A song that changed since its file was read is left out, and one
     * whose read fails is added to $failures. The batch's songs keep their order.
     *
     * @param list<PreparedSong>                       $songs
     * @param list<array{path: string, error: string}> $failures
     *
     * @return list<PreparedSong>
     */
    private function withRetaggedSongsLocked(array $songs, array &$failures): array
    {
        $retagged = array_filter($songs, static fn(array $song): bool => isset($song['retag']));
        if ($retagged === []) {
            return $songs;
        }

        $this->songService->lockForRetag(
            self::creditedIdentities($songs),
            self::genreNames($songs),
            array_map(static fn(array $song): Uuid => $song['song']->getId(), $retagged) |> array_values(...),
        );
        foreach ($retagged as $index => $song) {
            try {
                $fresh = $this->freshRetaggedSong($song);
            } catch (\Throwable $e) {
                $failures[] = $this->fileFailed($song['file'], $e);
                $fresh = null;
            }
            if ($fresh === null) {
                unset($songs[$index]);
            } else {
                $songs[$index] = self::withMatchedCreditsKept($fresh);
            }
        }

        return array_values($songs);
    }

    /**
     * Keeps the credits a match gave a retagged song, unless its tags credit their artists by
     * MusicBrainz ID, since such tags give the credits a match would. The song's tagged credit is
     * dropped then, so the batch neither finds nor creates the tagged artist, such as one named after
     * the two artists the match credited.
     *
     * @param PreparedSong $song
     *
     * @return PreparedSong
     */
    private static function withMatchedCreditsKept(array $song): array
    {
        $creditedById = ($song['credit']['identity'] ?? null)?->musicbrainzId !== null;
        if (!isset($song['retag']) || $creditedById || !$song['song']->isFieldMatched(MatchedSongField::Credits)) {
            return $song;
        }
        $song['credit'] = null;
        $song['retag']['keepsCredits'] = true;

        return $song;
    }

    /**
     * The song stored at a retagged file's path as the database holds it now, or null when it changed
     * since the file was read: it moved to another path or took other content.
     *
     * @param PreparedSong $song
     *
     * @return PreparedSong|null
     */
    private function freshRetaggedSong(array $song): ?array
    {
        $fresh = $this->songService->findFreshByUuid($song['song']->getId());
        if (
            $fresh === null
            || $fresh->getPath() !== $song['file']->absolutePath
            || $fresh->getHash() !== $song['song']->getHash()
        ) {
            return null;
        }
        $song['song'] = $fresh;

        return $song;
    }

    private function canMoveSource(Uuid $libraryId, string $previousPath, DiscoveredFile $file): bool
    {
        $inspection = $this->mediaFiles->inspect($libraryId, [$previousPath, $file->absolutePath]);
        if (!$inspection->rootAvailable) {
            return false;
        }

        $verdicts = [];
        foreach ($inspection->files as $check) {
            $verdicts[$check->path] = $check->verdict;
        }

        return (($verdicts[$previousPath] ?? null) === LibraryMediaFileVerdict::Missing
                || $this->mediaFiles->answersToOldName($libraryId, $previousPath, $file->absolutePath))
            && in_array(
                $verdicts[$file->absolutePath] ?? null,
                [
                    LibraryMediaFileVerdict::Deletable,
                    LibraryMediaFileVerdict::DirectoryNotWritable,
                ],
                true,
            );
    }

    /**
     * Drops the tagged credit of each known song that has an artist credit of any role, so a rescan
     * neither adds to nor replaces a song's credits, and finds or creates no artist for such a song.
     * A retagged song keeps its tagged credit, which replaces its credits.
     *
     * @param list<PreparedSong> $songs
     *
     * @return list<PreparedSong>
     */
    private function withTagCreditsOfUncreditedSongsOnly(array $songs): array
    {
        $known = array_filter(
            $songs,
            static fn(array $song): bool => $song['known'] && !isset($song['retag']) && $song['credit'] !== null,
        );
        if ($known === []) {
            return $songs;
        }

        $credited = array_flip($this->songService->findCreditedSongIds(array_map(
            static fn(array $song): Uuid => $song['song']->getId(),
            $known,
        ) |> array_values(...)));
        foreach (array_keys($known) as $index) {
            if (isset($credited[$songs[$index]['song']->getId()->toString()])) {
                $songs[$index]['credit'] = null;
            }
        }

        return $songs;
    }

    /**
     * Repairs a known song from its file: moves it to the file's path when the file was renamed,
     * takes its length from the audio, fills technical fields it lacks, takes the lyrics beside the
     * file unless its own were edited, and credits its tagged artists when it kept its tagged credit.
     * The song is written only when something changed.
     *
     * @param PreparedSong        $song
     * @param array<string, Uuid> $artistIds the artist of each identity, by its key
     *
     * @return bool whether the song gained a primary credit or a length
     */
    private function repairSong(array $song, array $artistIds): bool
    {
        $stored = $song['song'];
        $changed = isset($song['previousPath']);
        if ($changed) {
            $stored->updateSourcePath($song['file']->absolutePath);
        }
        $gainedLength = false;
        $probe = $song['probe'] ?? null;
        if ($probe !== null) {
            if (
                $stored->getContainerFormat() === null
                || $stored->getStreamIndex() === null
                || $stored->getCodec() === null
            ) {
                $this->applyAudioProbe($stored, $probe);
                $changed = true;
            }
            $length = $probe->length();
            if ($stored->getLength() !== $length) {
                $stored->updateLength($length);
                $changed = true;
                $gainedLength = $length !== null;
            }
        }
        $changed = $stored->takeLyricsFile($song['lyrics'] ?? null) || $changed;
        if ($changed) {
            $this->songService->persist($stored);
        }

        if ($song['credit'] === null) {
            return $gainedLength;
        }
        $this->creditArtists($stored->getId(), $song['credit'], $artistIds);

        return true;
    }

    /**
     * Updates the song stored at a retagged file's path from the file. The song takes the file's hash,
     * size and technical fields, the length of its audio and its unlocked tag fields, though a field a
     * match set changes only when the tags carry a value for it. The credits its tags give replace
     * every credit it held, hand-made ones and a match's too; tags that name no artist leave it
     * without credits. Credits a match gave stay instead when the batch kept them. The song keeps its
     * ID, album, MusicBrainz ID and genres, and takes the lyrics beside the file unless its own were
     * edited.
     *
     * @param PreparedSong        $song
     * @param Retag               $retag
     * @param array<string, Uuid> $artistIds the artist of each identity, by its key
     *
     * @return bool whether the song was given a primary credit or a length
     */
    private function retagSong(array $song, array $retag, array $artistIds): bool
    {
        $stored = $song['song'];
        $fields = $retag['fields'];
        $stored->updateFromTags(
            title: $fields['title'],
            track: $fields['track'],
            disc: $fields['disc'],
            year: $fields['year'],
            comment: $fields['comment'],
            tagged: $retag['tagged'],
        );
        $stored->updateAudioMetadata(size: $song['file']->size, hash: $song['file']->hash);
        $this->applyAudioProbe($stored, $retag['probe']);
        $length = $retag['probe']->length();
        $gainedLength = $length !== null && $stored->getLength() !== $length;
        $stored->updateLength($length);
        $stored->takeLyricsFile($song['lyrics'] ?? null);
        $keepsCredits = $retag['keepsCredits'] ?? false;
        if (!$keepsCredits) {
            $stored->forgetMatchedFields(MatchedSongField::Credits);
        }
        $this->songService->persist($stored);

        if ($keepsCredits) {
            return $gainedLength;
        }
        $this->songService->removeArtistCredits($stored->getId());
        if ($song['credit'] === null) {
            return $gainedLength;
        }
        $this->creditArtists($stored->getId(), $song['credit'], $artistIds);

        return true;
    }

    private function applyAudioProbe(Song $song, AudioProbeResult $probe): void
    {
        $song->updateAudioMetadata(
            bitrate: $probe->bitrate,
            sampleRate: $probe->sampleRate,
            channels: $probe->channels,
            codec: $probe->codec,
            containerFormat: $probe->containerFormat,
            streamIndex: $probe->streamIndex,
        );
    }

    /**
     * Finds or creates the credited artists of the batch's songs in one call that locks them all,
     * before the batch writes any song. The resolution also names the artists it identified.
     *
     * @param list<PreparedSong> $songs
     */
    private function resolveArtists(array $songs): ArtistResolution
    {
        $identities = self::creditedIdentities($songs);

        return $identities === [] ? new ArtistResolution([]) : $this->artistIdentities->resolveReporting($identities);
    }

    /**
     * The artist of each tagged credit of the songs, primary and featured, in song order.
     *
     * @param list<PreparedSong> $songs
     *
     * @return list<ArtistIdentity>
     */
    private static function creditedIdentities(array $songs): array
    {
        $identities = [];
        foreach ($songs as $song) {
            if ($song['credit'] !== null) {
                array_push($identities, $song['credit']['identity'], ...$song['credit']['featured']);
            }
        }

        return $identities;
    }

    /**
     * Finds or creates the genres of the batch's songs in one call that locks them all, before the
     * batch writes any song.
     *
     * @param list<PreparedSong> $songs
     *
     * @return array<string, Uuid> the genre of each tagged name
     */
    private function findOrCreateGenres(array $songs): array
    {
        $names = self::genreNames($songs);

        return $names === [] ? [] : $this->genreService->findOrCreateForImport($names);
    }

    /**
     * Every genre the songs' tags name, each name once.
     *
     * @param list<PreparedSong> $songs
     *
     * @return list<string>
     */
    private static function genreNames(array $songs): array
    {
        return array_column($songs, 'genres')
            |> (static fn(array $genres): array => array_merge(...$genres))
            |> array_unique(...)
            |> array_values(...);
    }

    /**
     * @param SongCredit|null     $credit
     * @param array<string, Uuid> $artistIds the artist of each identity, by its key
     * @param list<Uuid>          $genreIds
     */
    private function writeSong(Song $song, ?array $credit, array $artistIds, array $genreIds): void
    {
        $this->songService->persist($song);

        if ($credit !== null) {
            $this->creditArtists($song->getId(), $credit, $artistIds);
        }

        foreach ($genreIds as $genreId) {
            $this->genreService->addSongToGenre($genreId, $song->getId());
        }
    }

    /**
     * Credits the song to its tagged artist as primary artist, under the name its tags give, and to
     * each featured artist under that artist's tagged name.
     *
     * @param SongCredit          $credit
     * @param array<string, Uuid> $artistIds the artist of each identity, by its key
     */
    private function creditArtists(Uuid $songId, array $credit, array $artistIds): void
    {
        $this->songService->addArtistCredit(
            $songId,
            $artistIds[$credit['identity']->key()],
            ArtistRole::Primary->value,
            $credit['creditedName'],
        );
        foreach ($credit['featured'] as $featured) {
            $this->songService->addArtistCredit(
                $songId,
                $artistIds[$featured->key()],
                ArtistRole::Featured->value,
                $featured->name,
            );
        }
    }

    /**
     * Marks the index rows of files whose content is not a container of their kind unavailable,
     * so a song or video imported from one before no longer plays. This runs outside the write
     * transactions, and the next incremental scan reads such a file again.
     *
     * @param list<string> $paths
     */
    private function markRefusedUnavailable(Uuid $libraryId, array $paths): void
    {
        if ($paths !== []) {
            $this->mediaFiles->markUnavailable($libraryId, $paths);
        }
    }

    /**
     * Until this is recorded, a scan takes the import for lost and publishes the files again.
     *
     * @param array<DiscoveredFile> $files
     */
    private function recordImports(Uuid $libraryId, array $files): void
    {
        if ($files !== []) {
            $this->mediaFiles->recordImports($libraryId, array_column($files, 'hash', 'absolutePath'));
        }
    }

    /** @return array{path: string, error: string} */
    private function fileFailed(DiscoveredFile $file, \Throwable $e): array
    {
        $this->logger->warning('Failed to process file', [
            'path' => $file->absolutePath,
            'error' => $e->getMessage(),
        ]);

        return ['path' => $file->absolutePath, 'error' => $e->getMessage()];
    }

    /** @param list<DiscoveredFile> $files the message's files that still exist */
    private function processVideoFiles(FilesDiscovered $message, array $files): void
    {
        $failures = [];
        $committedPaths = [];
        $ingest = $message->libraryType === 'tv_show' ? $this->tvLibraryIngest : $this->movieFileIngest;
        $library = $message->libraryId;
        $videoFiles = array_filter(
            $files,
            static fn (DiscoveredFile $file): bool => $file->isVideo() && $ingest->accepts($file),
        ) |> array_values(...);
        foreach (array_chunk($videoFiles, self::BATCH_SIZE) as $batch) {
            $result = $this->videoFileIngest->importBatch(
                $library,
                $batch,
                static fn (array $files): array => $ingest->prepareBatch($library, $files),
                static function (DiscoveredFile $file, Video $video, array $known) use ($ingest, $library): void {
                    $ingest->ingestFile($library, $file, $video, $known);
                },
                $ingest->flush(...),
            );
            array_push($failures, ...$result['failures']);
            $written = $result['writtenPaths'];
            if ($written === null) {
                $this->requeueWhileHeld(new FilesDiscovered(
                    $message->libraryId,
                    $message->libraryType,
                    $message->directory,
                    array_filter(
                        $files,
                        static fn(DiscoveredFile $file): bool => !isset($committedPaths[$file->absolutePath]),
                    ) |> array_values(...),
                ));

                return;
            }
            foreach ($written as $path) {
                $committedPaths[$path] = true;
            }
            $this->requestVideoMatches($message->libraryId, array_filter(
                $batch,
                static fn (DiscoveredFile $file): bool => isset($committedPaths[$file->absolutePath]),
            ) |> array_values(...));
        }
        $this->requestVideoMatches($message->libraryId, array_filter(
            $files,
            static fn (DiscoveredFile $file): bool => !$file->isVideo(),
        ) |> array_values(...));

        $this->recordImports($library, $failures === [] ? $files : array_filter(
            $files,
            static fn (DiscoveredFile $file): bool => isset($committedPaths[$file->absolutePath]),
        ));
        if ($failures !== []) {
            throw new RuntimeException($this->buildFailureMessage($failures));
        }
    }

    /** @param list<DiscoveredFile> $files */
    private function requestVideoMatches(Uuid $libraryId, array $files): void
    {
        if ($files === []) {
            return;
        }
        try {
            $this->videoMatches->requestAfterImport($libraryId, array_map(
                static fn (DiscoveredFile $file): string => $file->relativePath,
                $files,
            ));
        } catch (\Throwable $failure) {
            $this->logger->warning('Video files were imported but their match requests could not be queued.', [
                'library_id' => $libraryId->toString(),
                'exception' => $failure,
            ]);
        }
    }

    /**
     * @param list<DiscoveredFile> $files
     * @return array{Album|null}|null Null means a delete holds the library.
     */
    private function resolveAlbum(Uuid $libraryId, string $directory, array &$files): ?array
    {
        $candidates = array_filter($files, static fn(DiscoveredFile $file): bool => $file->isAudio()) |> array_values(...);
        while ($candidates !== []) {
            $anchor = $candidates[0];
            $metadata = null;
            foreach ($candidates as $candidate) {
                $metadata = $this->metadataReader->readMetadata($this->place($libraryId, $candidate->absolutePath));
                if ($metadata !== null) {
                    $anchor = $candidate;
                    break;
                }
            }
            $title = $metadata?->getAlbum() ?? basename($directory);
            if (trim($title) === '' || trim($title) === '.') {
                return [null];
            }
            $current = [];
            $resolved = $this->transaction->run(function () use (
                $libraryId,
                $candidates,
                $anchor,
                $metadata,
                $title,
                &$current
            ): ?array {
                if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                    return null;
                }
                $hashes = $this->mediaFiles->lockAvailableHashesByPathsForImport($libraryId, array_map(
                    static fn(DiscoveredFile $file): string => $file->absolutePath,
                    $candidates,
                ));
                $current = array_filter(
                    $candidates,
                    static fn(DiscoveredFile $file): bool => ($hashes[$file->absolutePath] ?? null) === $file->hash,
                ) |> array_values(...);
                if (($hashes[$anchor->absolutePath] ?? null) !== $anchor->hash) {
                    return [null];
                }
                $album = $this->albumService->findByTitleAndLibrary($title, $libraryId);
                if ($album !== null) {
                    return [$album];
                }
                $album = Album::create($libraryId, $title, AlbumType::Studio->value, year: $metadata?->getYear());
                $this->albumService->persist($album);
                $this->albumService->flush();

                return [$album];
            });
            if ($resolved === null || $resolved[0] !== null) {
                if ($resolved !== null) {
                    $files = $current;
                }

                return $resolved;
            }
            // An ineligible anchor is absent from this next, strictly smaller candidate set.
            $candidates = $current;
        }

        return [null];
    }

    /**
     * Puts the message, or what is left of it, back on its queue with a delay. The delete renews
     * its claim while it runs and the claim lapses with its lease when the delete dies, so the
     * import runs in the end.
     */
    private function requeueWhileHeld(FilesDiscovered $message): void
    {
        $this->logger->info('A delete with files holds library {library_id}; the import of {directory} waits for it.', [
            'library_id' => $message->libraryId->toString(),
            'directory' => $message->directory,
        ]);

        $this->messageBus->dispatch($message, [
            new TransportNamesStamp(['async']),
            new DelayStamp(self::HELD_LIBRARY_RETRY_DELAY_MS),
        ]);
    }

    /**
     * The message's files that exist now, and a failure for each file in doubt that a title plays
     * from. The confirmed missing files retain their file index rows as unavailable, so the next
     * incremental scan imports a file that comes back at its path. So do files in doubt that no
     * title was imported from; a title in doubt keeps its availability, because its drive may only
     * be disconnected, and the failed import runs again.
     *
     * @return array{list<DiscoveredFile>, list<array{path: string, error: string}>}
     */
    private function presentFiles(FilesDiscovered $message): array
    {
        $files = $this->currentFiles($message->libraryId, array_values($message->files));
        if ($files === []) {
            return [[], []];
        }
        $missing = $this->mediaFiles->markMissingUnavailable(
            $message->libraryId,
            array_map(static fn(DiscoveredFile $file): string => $file->absolutePath, $files),
        );
        if ($missing === []) {
            return [$files, []];
        }

        $titled = $this->titledFiles->among($message, array_filter(
            $files,
            static fn(DiscoveredFile $file): bool => isset($missing[$file->absolutePath]),
        ) |> array_values(...));
        $skipped = array_diff_key($missing, $titled);
        $untitled = array_filter($skipped, is_string(...)) |> array_keys(...);
        if ($untitled !== []) {
            $this->mediaFiles->markUnavailable($message->libraryId, $untitled);
        }
        if ($skipped !== []) {
            $this->logger->info('Skipping {count} file(s) deleted, or moved outside the library, since the scan found them; a scan imports any that come back.', [
                'count' => count($skipped),
                'paths' => array_keys($skipped),
            ]);
        }

        return [
            array_filter(
                $files,
                static fn(DiscoveredFile $file): bool => !array_key_exists($file->absolutePath, $missing),
            ) |> array_values(...),
            array_map(
                fn(DiscoveredFile $file): array => $this->fileFailed($file, new RuntimeException(sprintf(
                    'The folder %s is empty or cannot be read.',
                    $missing[$file->absolutePath],
                ))),
                array_values($titled),
            ),
        ];
    }

    /** @param list<DiscoveredFile> $files
     * @return list<DiscoveredFile>
     */
    private function currentFiles(Uuid $libraryId, array $files): array
    {
        $hashes = $this->mediaFiles->findAvailableHashesByPaths($libraryId, array_map(
            static fn(DiscoveredFile $file): string => $file->absolutePath,
            $files,
        ));

        return array_filter(
            $files,
            static fn(DiscoveredFile $file): bool => ($hashes[$file->absolutePath] ?? null) === $file->hash,
        ) |> array_values(...);
    }

    private function detectMimeType(string $extension): string
    {
        return MediaContainer::forExtension($extension)?->mediaType() ?? 'application/octet-stream';
    }

    private function extractTrackNumberFromFilename(string $path): ?int
    {
        $filename = pathinfo($path, PATHINFO_FILENAME);
        if (preg_match('/^(\d+)\s*[-.\s]\s*(.+)$/', $filename, $matches)) {
            $trackNumber = (int) $matches[1];
            if ($trackNumber >= 1 && $trackNumber <= 99) {
                return $trackNumber;
            }
        }
        return null;
    }

    private function place(Uuid $libraryId, string $path): string
    {
        return FilePlace::of($this->mediaFiles, $libraryId, $path);
    }

    /**
     * The text of the `.lrc` file beside a song, read only when it resolves inside the song's library;
     * null when the file is blank.
     */
    private function findLyricsFile(Uuid $libraryId, string $audioPath): ?string
    {
        $lyricPath = pathinfo($audioPath, PATHINFO_DIRNAME)
            . DIRECTORY_SEPARATOR
            . pathinfo($audioPath, PATHINFO_FILENAME)
            . '.lrc';

        $lyrics = $this->mediaFiles->readSidecar($libraryId, $lyricPath, self::LYRICS_SIDECAR_BYTES);

        $text = $lyrics === null ? '' : TextFileDecoder::utf8($lyrics);

        return trim($text) === '' ? null : $text;
    }

    /**
     * @param array<int, array{path: string, error: string}> $failures
     */
    private function buildFailureMessage(array $failures): string
    {
        $details = array_map(
            static fn(array $failure): string => sprintf('%s: %s', $failure['path'], $failure['error']),
            $failures,
        );

        return sprintf('Failed to process %d file(s): %s', count($failures), implode('; ', $details));
    }

    /**
     * Requests automatic MusicBrainz matches for the albums the message touched, once their songs
     * are committed; the request decides which albums need one.
     *
     * The request is best-effort: a failure must not fail the ingest. A rescan of the albums, or a
     * library metadata sync from the admin panel, requests them again.
     *
     * @param list<Uuid> $albumIds
     */
    private function requestAlbumMatches(array $albumIds): void
    {
        if ($albumIds === []) {
            return;
        }

        try {
            $this->albumMatches->requestAfterImport(...$albumIds);
        } catch (\Throwable $e) {
            $this->logger->error('Could not request MusicBrainz matches for {count} album(s); a rescan or a library metadata sync from the admin panel requests them again.', [
                'count' => count($albumIds),
                'album_ids' => array_map(static fn(Uuid $id): string => $id->toString(), $albumIds),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Requests lyrics for songs that a flush has just committed, then forgets them.
     *
     * The request is best-effort: a failure must not fail the ingest, whose retry
     * finds these songs committed and complete and requests nothing for them. Failed
     * songs stay pending, so the next flush asks again; after the last flush the bulk
     * lyrics fetch recovers them.
     *
     * @param list<Uuid> $songIds
     */
    private function requestLyricsFetch(array &$songIds): void
    {
        if ($songIds === []) {
            return;
        }

        try {
            $this->lyricsFetch->requestFetch(...$songIds);
        } catch (\Throwable $e) {
            $this->logger->error('Could not request lyrics for {count} song(s); they stay pending until the next flush.', [
                'count' => count($songIds),
                'song_ids' => array_map(static fn(Uuid $id): string => $id->toString(), $songIds),
                'exception' => $e,
            ]);

            return;
        }

        $songIds = [];
    }

    private function dispatchCoverExtraction(Album $album): void
    {
        $this->messageBus->dispatch(
            new ExtractAlbumCoverCommand($album->getId()),
        );
    }
}
