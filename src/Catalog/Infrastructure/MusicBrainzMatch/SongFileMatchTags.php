<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\MusicBrainzMatch;

use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MatchTagsInterface;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\ValueObject\MusicbrainzId;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Reads an album's release from its first files. A tagger writes the same values into every file of an
 * album, so files that disagree belong to different releases, whatever album title they share.
 */
final readonly class SongFileMatchTags implements MatchTagsInterface
{
    private const int FILES_READ = 3;

    public function __construct(
        private LibraryMediaFileResolverInterface $libraryFiles,
        private AlbumPortInterface $albums,
        private MetadataContentReaderPortInterface $reader,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function ofAlbum(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ReleaseTags
    {
        $files = array_slice($songs, 0, self::FILES_READ)
            |> (fn (array $first): array => array_map(fn (Song $song): ?ReleaseTags => $this->read($album->getLibraryId(), $song, $modifiedSince)['release'] ?? null, $first))
            |> array_filter(...);

        return new ReleaseTags(
            releaseId: self::agreed(array_column($files, 'releaseId')),
            barcode: self::agreed(array_column($files, 'barcode')),
            catalogNumbers: self::agreed(array_column($files, 'catalogNumbers')) ?? [],
        );
    }

    #[\Override]
    public function recordingIdOf(Song $song): ?string
    {
        $album = $this->albums->findByUuid($song->getAlbumId());

        return $album === null ? null : $this->read($album->getLibraryId(), $song)['recordingId'] ?? null;
    }

    /**
     * The one value that the files hold, whichever of them hold none.
     *
     * @template T of string|list<string>
     *
     * @param array<T|null> $values
     *
     * @return T|null
     */
    private static function agreed(array $values): string|array|null
    {
        $held = array_unique(array_filter($values), SORT_REGULAR);

        return count($held) === 1 ? array_first($held) : null;
    }

    private static function id(?string $tag): ?string
    {
        return MusicbrainzId::tryFromString($tag)?->toString();
    }

    /** @return array{recordingId: string|null, release: ReleaseTags}|null what the song's file says; null when it cannot be read or is older than $modifiedSince */
    private function read(Uuid $libraryId, Song $song, ?DateTimeImmutable $modifiedSince = null): ?array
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
            $tags = $this->reader->readMetadata($path);

            return $tags === null ? null : [
                'recordingId' => self::id($tags->getMbid()),
                'release' => new ReleaseTags(
                    self::id($tags->getMbAlbumId()),
                    // Taggers write zeros, or a word such as "[none]", for a release that has no barcode or number.
                    preg_match('/[1-9]/', $tags->getBarcode() ?? '') === 1 ? $tags->getBarcode() : null,
                    array_filter($tags->getCatalogNumbers(), static fn (string $number): bool => preg_match('/\d/', $number) === 1) |> array_values(...),
                ),
            ];
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the tags of song {song_id} for a MusicBrainz match; it goes on without them.', [
                'song_id' => $song->getId()->toString(),
                'exception' => $error,
            ]);

            return null;
        }
    }
}
