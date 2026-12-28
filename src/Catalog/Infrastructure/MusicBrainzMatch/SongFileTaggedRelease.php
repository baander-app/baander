<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\MusicBrainzMatch;

use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Port\TaggedReleaseInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\ValueObject\MusicbrainzId;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Reads the release ID from the album's first files. A tagger writes the same one into every file of
 * an album, so files that disagree belong to different releases, whatever album title they share.
 */
final readonly class SongFileTaggedRelease implements TaggedReleaseInterface
{
    private const int FILES_READ = 3;

    public function __construct(
        private LibraryMediaFileResolverInterface $libraryFiles,
        private MetadataContentReaderPortInterface $reader,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function releaseIdOf(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ?string
    {
        $releaseIds = array_slice($songs, 0, self::FILES_READ)
            |> (fn (array $first): array => array_map(fn (Song $song): ?string => $this->releaseIdIn($album->getLibraryId(), $song, $modifiedSince), $first))
            |> array_filter(...)
            |> array_unique(...);

        return count($releaseIds) === 1 ? array_first($releaseIds) : null;
    }

    private function releaseIdIn(Uuid $libraryId, Song $song, ?DateTimeImmutable $modifiedSince): ?string
    {
        try {
            $path = $this->libraryFiles->resolve($libraryId, $song->getPath());
        } catch (InvalidArgumentException) {
            // The file is gone, its drive is away, or it lies outside the library.
            return null;
        }
        if ($modifiedSince !== null && (int) @filemtime($path) < $modifiedSince->getTimestamp()) {
            return null;
        }

        try {
            return ($this->reader->readMetadata($path)?->getMbAlbumId() |> MusicbrainzId::tryFromString(...))?->toString();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the tags of song {song_id} for a MusicBrainz match; it goes on without them.', [
                'song_id' => $song->getId()->toString(),
                'exception' => $error,
            ]);

            return null;
        }
    }
}
