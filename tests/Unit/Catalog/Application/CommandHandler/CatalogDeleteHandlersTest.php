<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\CommandHandler;

use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\Command\Movie\DeleteMovieCommand;
use App\Catalog\Application\Command\Song\DeleteSongCommand;
use App\Catalog\Application\CommandHandler\Album\DeleteAlbumHandler;
use App\Catalog\Application\Service\CoverImageDiscarder;
use App\Catalog\Application\Service\MovieArtwork\UploadedMovieArtwork;
use App\Catalog\Application\CommandHandler\Movie\DeleteMovieHandler;
use App\Catalog\Application\CommandHandler\Song\DeleteSongHandler;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Port\LibraryMediaFileCheck;
use App\Library\Application\Port\LibraryMediaFileClaim;
use App\Library\Application\Port\LibraryMediaFileDeletionResult;
use App\Library\Application\Port\LibraryMediaFileInspection;
use App\Library\Application\Port\LibraryMediaFileLeft;
use App\Library\Application\Port\LibraryMediaFileLeftReason;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\LibraryMediaFileVerdict;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\DeletionInterruptedException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Application\Port\TitleRowsLockInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\TitleDeletionLocks;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\Deletions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Psr\Log\NullLogger;

/**
 * The delete use cases check files before the transaction, delete rows and file index rows in
 * it, and unlink files and discard covers only after it commits.
 */
final class CatalogDeleteHandlersTest extends TestCase
{
    /** @var list<string> what happened, in order */
    private array $log = [];
    private ?\Throwable $claimFailure = null;
    private ?\Throwable $prepareFailure = null;
    private ?\Throwable $transactionFailure = null;
    private ?LibraryMediaFileClaim $claim = null;
    /** @var list<LibraryMediaFileLeft> */
    private array $leftOnDisk = [];
    /** @var list<array{Uuid, list<string>}> */
    private array $prepared = [];
    private ?Image $cover = null;
    /** Runs while the claim is taken, as an import's write that the claim waits for. */
    private ?\Closure $duringClaim = null;

    /**
     * The claim waits for an import's write in flight, and no import writes after it, so the
     * songs read after the claim are all the songs the album delete removes.
     */
    public function testAnAlbumDeleteWithFilesReadsItsSongsAfterTheClaimSoItChecksSongsAnImportCommittedFirst(): void
    {
        $album = $this->albumWithCover();
        $songs = [$this->song($album, '/music/a.flac')];
        $this->duringClaim = function () use (&$songs, $album): void {
            $songs[] = $this->song($album, '/music/b.flac');
        };
        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('findByPublicId')->willReturn($album);
        $albums->method('delete')->willReturnCallback(function (): void {
            $this->log[] = 'delete album';
        });
        $songPort = $this->createStub(SongPortInterface::class);
        $songPort->method('findByAlbumSortedByTrack')->willReturnCallback(function () use (&$songs): array {
            $this->log[] = 'read songs';

            return $songs;
        });
        $handler = new DeleteAlbumHandler($albums, $songPort, $this->mediaFiles(), Deletions::withoutLock($this->transaction()), $this->parts(), $this->discarder());

        $result = $handler(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true));

        self::assertSame(['claim', 'read songs', 'prepare'], array_slice($this->log, 0, 3));
        self::assertEquals([[$album->getLibraryId(), ['/music/a.flac', '/music/b.flac']]], $this->prepared);
        self::assertSame(['albums' => 1, 'songs' => 2, 'coverImages' => 1], $result->deleted);
        self::assertSame(['/music/a.flac', '/music/b.flac'], $result->removed);
    }

    public function testAnAlbumDeleteWithFilesChecksFirstThenDeletesRowsAndIndexRowsTogetherAndUnlinksAfterTheCommit(): void
    {
        $album = $this->albumWithCover();
        $songs = [$this->song($album, '/music/a.flac'), $this->song($album, '/music/b.flac')];

        $result = $this->albumHandler($album, $songs)(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true));

        self::assertSame(
            ['claim', 'prepare', 'begin', 'delete album', 'delete 2 index rows', 'commit', 'delete files', 'delete image', 'delete image file', 'release'],
            $this->log,
        );
        self::assertEquals([[$album->getLibraryId(), ['/music/a.flac', '/music/b.flac']]], $this->prepared);
        self::assertSame(['albums' => 1, 'songs' => 2, 'coverImages' => 1], $result->deleted);
        self::assertSame(['/music/a.flac', '/music/b.flac'], $result->removed);
        self::assertFalse($result->leftAny());
    }

    /** A playlist with one of its songs waits for a transaction that deletes some of them, not for all. */
    public function testAnAlbumOfVeryManySongsGoesInPartsWithTheirFiles(): void
    {
        $album = $this->albumWithCover();
        $songs = array_map(fn (int $number): Song => $this->song($album, "/music/{$number}.flac"), range(1, 135));

        $result = $this->albumHandler($album, $songs)(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true));

        self::assertSame(
            [
                'claim', 'prepare',
                'begin', 'delete 10 songs', 'delete 10 index rows', 'commit', 'delete files',
                'begin', 'delete 20 songs', 'delete 20 index rows', 'commit', 'delete files',
                'begin', 'delete 40 songs', 'delete 40 index rows', 'commit', 'delete files',
                'begin', 'delete album', 'delete 65 index rows', 'commit', 'delete files',
                'delete image', 'delete image file', 'release',
            ],
            $this->log,
        );
        self::assertSame(135, $result->deleted['songs']);
        self::assertSame(array_map(static fn (Song $song): string => $song->getPath(), $songs), $result->removed);
    }

    public function testARefusedFileCheckChangesNothing(): void
    {
        $album = $this->albumWithCover();
        $this->prepareFailure = new InvalidInputException('These files lie outside the root of the library.');

        try {
            $this->albumHandler($album, [$this->song($album, '/elsewhere/a.flac')])(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true));
            self::fail('The refused check must reach the caller.');
        } catch (InvalidInputException) {
        }

        self::assertSame(['claim', 'prepare', 'release'], $this->log);
    }

    public function testALibraryAnotherHolderClaimedRefusesTheDeleteBeforeAnyCheck(): void
    {
        $album = $this->albumWithCover();
        $this->claimFailure = new ConflictException('A scan is already in progress for the library "Music".', ['reason' => 'library_busy', 'holder' => 'scan']);

        $this->expectOutcome(ConflictException::class, fn () => $this->albumHandler($album, [$this->song($album, '/music/a.flac')])(
            new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true),
        ));

        self::assertSame(['claim'], $this->log, 'Nothing was claimed, so nothing is released.');
    }

    public function testAFailedTransactionReleasesTheClaimAndUnlinksNothing(): void
    {
        $album = $this->albumWithCover();
        $this->transactionFailure = new \RuntimeException('The catalog delete failed.');

        $this->expectOutcome(\RuntimeException::class, fn () => $this->albumHandler($album, [$this->song($album, '/music/a.flac')])(
            new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true),
        ));
        $this->expectOutcome(\RuntimeException::class, fn () => $this->songHandler($album, $this->song($album, '/music/b.flac'))(
            new DeleteSongCommand($this->song($album, '/music/c.flac')->getPublicId()->toString(), deleteFile: true),
        ));

        self::assertSame(
            ['claim', 'prepare', 'begin', 'delete album', 'delete 1 index rows', 'rollback', 'release', 'claim', 'prepare', 'begin', 'delete song', 'delete 1 index rows', 'rollback', 'release'],
            $this->log,
        );
    }

    public function testAnAlbumInUseAllTheTimeSaysHowItGoesOn(): void
    {
        $album = $this->albumWithCover();
        $this->transactionFailure = new class('lock timeout') extends \RuntimeException implements LockWaitFault {};

        $this->expectOutcome(DeletionInterruptedException::class, fn () => $this->albumHandler($album, [$this->song($album, '/music/a.flac')])(
            new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true),
        ));

        self::assertNotContains('delete files', $this->log);
        self::assertSame('release', $this->log[array_key_last($this->log)]);
    }

    public function testAFileLeftOnDiskIsReportedAfterTheRowsAreDeleted(): void
    {
        $album = $this->albumWithCover();
        $this->leftOnDisk = [new LibraryMediaFileLeft('/music/a.flac', LibraryMediaFileLeftReason::UnlinkFailed, 'Permission denied')];

        $result = $this->albumHandler($album, [$this->song($album, '/music/a.flac')])(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true));

        self::assertContains('commit', $this->log);
        self::assertTrue($result->leftAny());
        self::assertSame([['path' => '/music/a.flac', 'reason' => 'unlink_failed', 'detail' => 'Permission denied']], $result->left);
        self::assertSame([], $result->removed);
    }

    public function testAnAlbumDeleteWithoutFilesLeavesTheMediaFilesAloneAndKeepCoverKeepsTheImage(): void
    {
        $album = $this->albumWithCover();

        $result = $this->albumHandler($album, [$this->song($album, '/music/a.flac')])(
            new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: false, deleteCover: false),
        );

        self::assertSame(['begin', 'delete album', 'commit'], $this->log);
        self::assertSame(['albums' => 1, 'songs' => 1, 'coverImages' => 0], $result->deleted);
        self::assertSame([[], [], []], [$result->removed, $result->missing, $result->left]);
    }

    public function testAnAlbumThatDoesNotExistOrAMalformedIdChangesNothing(): void
    {
        $album = $this->albumWithCover();
        $handler = $this->albumHandler(null, []);

        $this->expectOutcome(NotFoundException::class, fn () => $handler(new DeleteAlbumCommand($album->getPublicId()->toString(), deleteFiles: true)));
        $this->expectOutcome(InvalidInputException::class, fn () => $handler(new DeleteAlbumCommand('not a public id')));
        self::assertSame([], $this->log);
    }

    public function testASongDeleteWithItsFileChecksThePathAgainstItsAlbumsLibrary(): void
    {
        $album = Album::create(new Uuid(), 'Album', 'album');
        $song = $this->song($album, '/music/a.flac');

        $result = $this->songHandler($album, $song)(new DeleteSongCommand($song->getPublicId()->toString(), deleteFile: true));

        self::assertSame(['claim', 'prepare', 'begin', 'delete song', 'delete 1 index rows', 'commit', 'delete files', 'release'], $this->log);
        self::assertEquals([[$album->getLibraryId(), ['/music/a.flac']]], $this->prepared);
        self::assertSame(['songs' => 1], $result->deleted);
        self::assertSame(['/music/a.flac'], $result->removed);
    }

    public function testAMovieDeleteTakesItsUnlinkedVideosAndItsUploadedArtwork(): void
    {
        $movie = Movie::create(new Uuid(), 'Movie');
        $this->cover = $this->image('movie', sprintf('images/movie/%s/poster.jpg', $movie->getId()->toString()));
        $movie->setPosterUrl('/api/images/' . $this->cover->getPublicId()->toString() . '/file');
        $first = new Uuid();
        $second = new Uuid();
        $movies = $this->createStub(MoviePortInterface::class);
        $movies->method('findByPublicId')->willReturn($movie);
        $movies->method('delete')->willReturnCallback(function (): void {
            $this->log[] = 'delete movie';
        });
        $videos = $this->createMock(VideoRepositoryInterface::class);
        $videos->method('onlyInMovie')->willReturn([$first]);
        $videos->expects(self::once())->method('lockMovieForDelete')
            ->with($movie->getId())
            ->willReturnCallback(function () use ($first, $second): array {
                $this->log[] = 'lock movie and videos';

                return [$first, $second];
            });
        $videos->expects(self::once())->method('deleteUnlinked')
            ->with(self::callback(static fn (array $ids): bool => $ids == [$first, $second]))
            ->willReturnCallback(function (): int {
                $this->log[] = 'delete unlinked videos';

                return 1;
            });

        $handler = new DeleteMovieHandler(
            $movies,
            $videos,
            Deletions::withoutLock($this->transaction()),
            new UploadedMovieArtwork($this->images()),
            $this->discarder(),
            new TitleDeletionLocks([$this->holders([$first])], [$this->memberRows([$first])]),
        );
        $result = $handler(new DeleteMovieCommand($movie->getPublicId()->toString()));

        self::assertSame(
            [
                'begin', 'lock holders', 'lock movie and videos', 'lock member rows',
                'delete movie', 'delete unlinked videos', 'commit', 'delete image', 'delete image file',
            ],
            $this->log,
        );
        self::assertSame(['movies' => 1, 'videos' => 1], $result->deleted);
    }

    /** @param list<Song> $songs */
    private function albumHandler(?Album $album, array $songs): DeleteAlbumHandler
    {
        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('findByPublicId')->willReturn($album);
        $albums->method('delete')->willReturnCallback(function (Album $deleted, bool $deleteCover): void {
            self::assertFalse($deleteCover, 'the handler discards the cover itself, after the commit');
            $this->log[] = 'delete album';
        });
        $songPort = $this->createStub(SongPortInterface::class);
        $songPort->method('findByAlbumSortedByTrack')->willReturn($songs);
        $songPort->method('deleteLocked')->willReturnCallback(function (array $some): void {
            $this->log[] = sprintf('delete %d songs', count($some));
        });

        return new DeleteAlbumHandler($albums, $songPort, $this->mediaFiles(), Deletions::withoutLock($this->transaction()), $this->parts(), $this->discarder());
    }

    private function songHandler(Album $album, Song $song): DeleteSongHandler
    {
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('findByPublicId')->willReturn($song);
        $songs->method('delete')->willReturnCallback(function (): void {
            $this->log[] = 'delete song';
        });
        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('findByUuid')->willReturn($album);

        return new DeleteSongHandler($songs, $albums, $this->mediaFiles(), Deletions::withoutLock($this->transaction()));
    }

    private function albumWithCover(): Album
    {
        $album = Album::create(new Uuid(), 'Album', 'album');
        $this->cover = $this->image();
        $album->setCoverImage($this->cover->getId());

        return $album;
    }

    private function song(Album $album, string $path): Song
    {
        return Song::create($album->getId(), basename($path), $path, 7, 'audio/flac');
    }

    private function image(string $owner = 'album', string $path = 'images/cover.jpg'): Image
    {
        return Image::create(
            path: $path,
            extension: 'jpg',
            mimeType: 'image/jpeg',
            size: 10,
            width: 1,
            height: 1,
            imageableType: $owner,
        );
    }

    private function images(): ImagePortInterface
    {
        $images = $this->createStub(ImagePortInterface::class);
        $images->method('findByUuid')->willReturnCallback(fn (Uuid $id): ?Image => $this->cover?->getId()->equals($id) === true ? $this->cover : null);
        $images->method('findByPublicId')->willReturnCallback(fn (PublicId $id): ?Image => $this->cover?->getPublicId()->equals($id) === true ? $this->cover : null);
        $images->method('delete')->willReturnCallback(function (): void {
            $this->log[] = 'delete image';
        });

        return $images;
    }

    private function discarder(): CoverImageDiscarder
    {
        $storage = $this->createStub(StoragePortInterface::class);
        $storage->method('delete')->willReturnCallback(function (): void {
            $this->log[] = 'delete image file';
        });

        return new CoverImageDiscarder($this->images(), $storage, new NullLogger());
    }

    private function parts(): DeletionInParts
    {
        return new DeletionInParts($this->createStub(SleeperInterface::class), new MockClock());
    }

    private function transaction(): TransactionPortInterface
    {
        return new class($this) implements TransactionPortInterface {
            public function __construct(private readonly CatalogDeleteHandlersTest $test)
            {
            }

            public function run(callable $operation): mixed
            {
                $this->test->record('begin');
                $result = $operation();
                $this->test->commit();

                return $result;
            }
        };
    }

    /** @param list<Uuid> $videos */
    private function holders(array $videos): TitleHoldersLockInterface
    {
        $holders = $this->createStub(TitleHoldersLockInterface::class);
        $holders->method('lockHolders')->willReturnCallback(function (DeletedTitles $titles) use ($videos): void {
            self::assertSame($videos, $titles->videos);
            $this->log[] = 'lock holders';
        });

        return $holders;
    }

    /** @param list<Uuid> $videos */
    private function memberRows(array $videos): TitleRowsLockInterface
    {
        $rows = $this->createStub(TitleRowsLockInterface::class);
        $rows->method('lockRows')->willReturnCallback(function (DeletedTitles $titles) use ($videos): void {
            self::assertSame($videos, $titles->videos);
            $this->log[] = 'lock member rows';
        });

        return $rows;
    }

    private function mediaFiles(): LibraryMediaFilesInterface
    {
        return new class($this) implements LibraryMediaFilesInterface {
            public function __construct(private readonly CatalogDeleteHandlersTest $test)
            {
            }

            public function inspect(Uuid $libraryId, array $paths): LibraryMediaFileInspection
            {
                throw new \LogicException('A delete does not inspect.');
            }

            public function isHeldByDelete(Uuid $libraryId): bool
            {
                throw new \LogicException('A delete does not ask whether a delete holds the library.');
            }

            public function isHeldByDeleteForImport(Uuid $libraryId): bool
            {
                throw new \LogicException('A delete does not ask whether a delete holds the library.');
            }

            public function findAvailableHashesByPaths(Uuid $libraryId, array $paths): array
            {
                throw new \LogicException('A delete does not read import observations.');
            }

            public function findAvailablePathsByHash(Uuid $libraryId, string $hash): array
            {
                throw new \LogicException('A delete does not read import observations.');
            }

            public function lockAvailableHashesByPathsForImport(Uuid $libraryId, array $paths): array
            {
                throw new \LogicException('A delete does not lock import observations.');
            }

            public function markMissingUnavailable(Uuid $libraryId, array $paths): array
            {
                throw new \LogicException('A delete does not look for missing paths.');
            }

            public function markUnavailable(Uuid $libraryId, array $paths): void
            {
                throw new \LogicException('A delete does not refuse files.');
            }

            public function recordImports(Uuid $libraryId, array $hashes): void
            {
                throw new \LogicException('A delete imports nothing.');
            }

            public function recordFailedImports(Uuid $libraryId, array $hashes): void
            {
                throw new \LogicException('A delete gives up on no import.');
            }

            public function answersToOldName(Uuid $libraryId, string $oldPath, string $newPath): bool
            {
                throw new \LogicException('A delete does not follow renamed files.');
            }

            public function realPath(Uuid $libraryId, string $path): ?string
            {
                throw new \LogicException('A delete opens no file.');
            }

            public function readSidecar(Uuid $libraryId, string $path, int $maxBytes): ?string
            {
                throw new \LogicException('A delete reads no sidecar.');
            }

            public function claim(Uuid $libraryId): LibraryMediaFileClaim
            {
                return $this->test->recordClaim($libraryId);
            }

            public function prepareDeletion(LibraryMediaFileClaim $claim, array $paths): LibraryMediaFileInspection
            {
                return $this->test->recordPrepare($claim, $paths);
            }

            public function deleteIndexRows(LibraryMediaFileInspection $deletion): void
            {
                $this->test->record('delete ' . count($deletion->paths()) . ' index rows');
            }

            public function deleteFiles(LibraryMediaFileClaim $claim, LibraryMediaFileInspection $deletion): LibraryMediaFileDeletionResult
            {
                return $this->test->recordDeleteFiles($claim, $deletion);
            }

            public function release(LibraryMediaFileClaim $claim): void
            {
                $this->test->recordRelease($claim);
            }
        };
    }

    /** @internal for the media files fake */
    public function recordClaim(Uuid $libraryId): LibraryMediaFileClaim
    {
        $this->log[] = 'claim';
        if ($this->claimFailure !== null) {
            throw $this->claimFailure;
        }
        if ($this->duringClaim !== null) {
            ($this->duringClaim)();
        }
        $this->claim = new LibraryMediaFileClaim($libraryId, new Uuid());

        return $this->claim;
    }

    /**
     * @internal for the media files fake
     * @param list<string> $paths
     */
    public function recordPrepare(LibraryMediaFileClaim $claim, array $paths): LibraryMediaFileInspection
    {
        self::assertSame($this->claim, $claim, 'The delete prepares under its own claim.');
        $this->log[] = 'prepare';
        if ($this->prepareFailure !== null) {
            throw $this->prepareFailure;
        }
        $this->prepared[] = [$claim->libraryId, $paths];

        return new LibraryMediaFileInspection(
            $claim->libraryId,
            '/music',
            array_map(static fn (string $path): LibraryMediaFileCheck => new LibraryMediaFileCheck($path, LibraryMediaFileVerdict::Deletable), $paths),
            false,
            true,
        );
    }

    /** @internal for the transaction and media files fakes */
    public function record(string $event): void
    {
        $this->log[] = $event;
    }

    /** @internal for the transaction fake */
    public function commit(): void
    {
        if ($this->transactionFailure !== null) {
            $this->log[] = 'rollback';

            throw $this->transactionFailure;
        }
        $this->log[] = 'commit';
    }

    /** @internal for the media files fake */
    public function recordRelease(LibraryMediaFileClaim $claim): void
    {
        self::assertSame($this->claim, $claim, 'The delete releases its own claim.');
        $this->log[] = 'release';
    }

    /** @internal for the media files fake */
    public function recordDeleteFiles(LibraryMediaFileClaim $claim, LibraryMediaFileInspection $deletion): LibraryMediaFileDeletionResult
    {
        self::assertSame($this->claim, $claim, 'The delete unlinks under its own claim.');
        $this->log[] = 'delete files';
        $left = array_map(static fn (LibraryMediaFileLeft $file): string => $file->path, $this->leftOnDisk);

        return new LibraryMediaFileDeletionResult(
            array_diff($deletion->paths(), $left) |> array_values(...),
            [],
            $this->leftOnDisk,
        );
    }

    /**
     * @param class-string<\Throwable> $expected
     * @param callable(): mixed        $action
     */
    private function expectOutcome(string $expected, callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $exception) {
            self::assertInstanceOf($expected, $exception);

            return;
        }
        self::fail(sprintf('Expected %s.', $expected));
    }
}
