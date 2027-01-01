<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler\Album;

use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\Command\CatalogDeletionResult;
use App\Catalog\Application\Service\CatalogInput;
use App\Catalog\Application\Service\CoverImageDiscarder;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Library\Application\Port\LibraryMediaFileDeletionResult;
use App\Library\Application\Port\LibraryMediaFileInspection;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\DeletionInterruptedException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes an album with every song on it.
 *
 * With the files, the delete claims the album's library first, so no scan runs and no import
 * writes songs until it ends, and releases the claim however it ends; the songs are read after
 * the claim, and every song path is checked before anything changes; the album, its songs and
 * their file index rows go in one transaction, and the files are unlinked after the commit. The
 * cover image is deleted after the commit too, so a rollback leaves the album with its cover.
 *
 * An album of very many songs loses most of them in transactions before that one, each with its file
 * index rows and then its files, because a playlist with one of the songs waits until the transaction
 * ends. A deletion that ends before the last one leaves an album with fewer songs.
 */
final readonly class DeleteAlbumHandler
{
    private const int SONGS_AT_ONCE = 100;

    public function __construct(
        private AlbumPortInterface $albums,
        private SongPortInterface $songs,
        private LibraryMediaFilesInterface $mediaFiles,
        private DeletionTransaction $deletions,
        private DeletionInParts $parts,
        private CoverImageDiscarder $covers,
    ) {
    }

    /**
     * @throws InvalidInputException when the public ID is malformed, or a song file lies outside the library root
     * @throws NotFoundException     when no album has the public ID
     * @throws ConflictException     with the files, when a scan or another delete holds the library, the library folder is unavailable, every file is already missing, or the server cannot write a song's directory
     */
    #[AsMessageHandler]
    public function __invoke(DeleteAlbumCommand $command): CatalogDeletionResult
    {
        $album = $this->albums->findByPublicId(CatalogInput::publicId($command->publicId))
            ?? throw new NotFoundException(sprintf('Album "%s" not found.', $command->publicId));
        $coverImageId = $command->deleteCover ? $album->getCoverImageId() : null;

        $claim = $command->deleteFiles ? $this->mediaFiles->claim($album->getLibraryId()) : null;
        try {
            // Read after the claim: an import's songs commit before the claim does, and no import
            // adds one after it, so every song the album delete removes has its path checked here.
            $songs = $this->songs->findByAlbumSortedByTrack($album->getId());
            $deletion = $claim !== null
                ? $this->mediaFiles->prepareDeletion($claim, array_map(static fn (Song $song): string => $song->getPath(), $songs))
                : null;

            $files = null;
            $deleteFiles = function (array $songs) use ($claim, $deletion, &$files): void {
                if ($claim !== null) {
                    $files = ($files ?? LibraryMediaFileDeletionResult::none())->with($this->mediaFiles->deleteFiles($claim, self::filesOf($songs, $deletion)));
                }
            };
            DeletionInterruptedException::guard($album->getTitle(), function () use ($album, $songs, $deletion, $deleteFiles): void {
                $left = $this->deleteMostSongs($songs, $deletion, $deleteFiles);
                $this->deletions->ofTitles(function () use ($album, $left, $deletion): \Closure {
                    $this->albums->lockForDeletion($album->getId());

                    return function () use ($album, $left, $deletion): void {
                        $this->albums->delete($album, deleteCover: false);
                        $this->deleteIndexRows($left, $deletion);
                    };
                });
                $deleteFiles($left);
            });

            if ($coverImageId !== null) {
                $this->covers->discard($coverImageId);
            }
        } finally {
            if ($claim !== null) {
                $this->mediaFiles->release($claim);
            }
        }

        return CatalogDeletionResult::of(
            ['albums' => 1, 'songs' => count($songs), 'coverImages' => $coverImageId !== null ? 1 : 0],
            $files,
        );
    }

    /**
     * Deletes songs of a very large album until few enough are left for the transaction of the album.
     *
     * @param list<Song>                 $songs
     * @param \Closure(list<Song>): void $deleteFiles after the commit that the songs went with
     *
     * @return list<Song> those that are left
     */
    private function deleteMostSongs(array $songs, ?LibraryMediaFileInspection $deletion, \Closure $deleteFiles): array
    {
        if (count($songs) <= self::SONGS_AT_ONCE) {
            return $songs;
        }

        $this->parts->run(function (int $most) use (&$songs, $deletion, $deleteFiles): bool {
            $some = array_slice($songs, 0, $most);
            $this->deletions->ofTitles(function () use ($some, $deletion): \Closure {
                $ids = array_map(static fn (Song $song): Uuid => $song->getId(), $some);
                $this->songs->lockForDeletion($ids);

                return function () use ($ids, $some, $deletion): void {
                    $this->songs->deleteLocked($ids);
                    $this->deleteIndexRows($some, $deletion);
                };
            });
            $deleteFiles($some);
            $songs = array_slice($songs, count($some));

            return count($songs) > self::SONGS_AT_ONCE;
        });

        return $songs;
    }

    /** @param list<Song> $songs */
    private function deleteIndexRows(array $songs, ?LibraryMediaFileInspection $deletion): void
    {
        if ($deletion !== null) {
            self::filesOf($songs, $deletion) |> $this->mediaFiles->deleteIndexRows(...);
        }
    }

    /** @param list<Song> $songs */
    private static function filesOf(array $songs, LibraryMediaFileInspection $deletion): LibraryMediaFileInspection
    {
        return $deletion->of(array_map(static fn (Song $song): string => $song->getPath(), $songs));
    }
}
