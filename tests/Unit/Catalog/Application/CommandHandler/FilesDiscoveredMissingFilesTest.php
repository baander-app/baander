<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\CommandHandler;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Catalog\Application\Port\AlbumMatchRequestInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistSyncRequestInterface;
use App\Catalog\Application\Port\GenrePortInterface;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Domain\Repository\MovieRepositoryInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Application\Service\VideoFileIngest;
use App\Catalog\Application\Service\VideoLibraryIngest;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Lyrics\Application\Port\LyricsFetchRequestInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\DiscoveredFileObservations;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * An import must not bring back songs a delete with files removes: it waits while a delete holds
 * the library, and it skips files that are gone, creating no album when none is left.
 */
final class FilesDiscoveredMissingFilesTest extends TestCase
{
    use DiscoveredFileObservations;

    public function testAnImportForALibraryHeldByADeleteIsRequeuedAndImportsNothingUntilTheClaimEnds(): void
    {
        $message = $this->music($this->file('/music/Album/01 One.mp3', 'hash-one'));
        $mediaFiles = $this->observedMediaFiles($this->createMock(LibraryMediaFilesInterface::class));
        $mediaFiles->expects($this->exactly(2))->method('isHeldByDelete')
            ->with($message->libraryId)
            ->willReturnOnConsecutiveCalls(true, false);
        $mediaFiles->method('markMissingUnavailable')->willReturn([]);
        $events = [];
        $requeueStamps = [];
        $songs = $this->createMock(SongPortInterface::class);
        $songs->expects($this->once())->method('persist')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'song persisted';
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->atLeastOnce())->method('dispatch')->willReturnCallback(
            /** @param array<StampInterface> $stamps */
            static function (object $dispatched, array $stamps = []) use ($message, &$events, &$requeueStamps): Envelope {
                if ($dispatched instanceof FilesDiscovered) {
                    self::assertSame($message, $dispatched);
                    $events[] = 'import requeued';
                    $requeueStamps[] = $stamps;
                }

                return new Envelope($dispatched);
            },
        );
        $handler = $this->handler($mediaFiles, songs: $songs, bus: $bus);

        $handler($message);

        self::assertSame(['import requeued'], $events, 'The held import goes back to the queue and imports nothing.');
        self::assertSame(['async'], $this->stamp($requeueStamps[0], TransportNamesStamp::class)->getTransportNames());
        self::assertGreaterThan(0, $this->stamp($requeueStamps[0], DelayStamp::class)->getDelay());

        $handler($message);

        self::assertSame(['import requeued', 'song persisted'], $events, 'Once the delete ends, the import runs.');
    }

    public function testAnImportWhoseFilesAreAllGoneCreatesNoAlbumAndNoSongs(): void
    {
        $message = $this->music(
            $this->file('/music/Album/01 One.mp3', 'hash-one'),
            $this->file('/music/Album/02 Two.mp3', 'hash-two'),
        );
        $mediaFiles = $this->observedMediaFiles($this->createStub(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturn(['/music/Album/01 One.mp3' => null, '/music/Album/02 Two.mp3' => null]);
        $albums = $this->createMock(AlbumPortInterface::class);
        $albums->expects($this->never())->method('findByTitleAndLibrary');
        $albums->expects($this->never())->method('persist');
        $songs = $this->createMock(SongPortInterface::class);
        $songs->expects($this->never())->method('persist');
        $metadata = $this->createMock(MetadataContentReaderPortInterface::class);
        $metadata->expects($this->never())->method('readMetadata');

        $this->handler($mediaFiles, albums: $albums, songs: $songs, metadata: $metadata)($message);
    }

    public function testAnImportWithOneFileGoneImportsTheOthers(): void
    {
        $message = $this->music(
            $this->file('/music/Album/01 Gone.mp3', 'hash-gone'),
            $this->file('/music/Album/02 Here.mp3', 'hash-here'),
        );
        $mediaFiles = $this->observedMediaFiles($this->createStub(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturnCallback(
            static fn (Uuid $libraryId, array $paths): array => array_fill_keys(array_intersect($paths, ['/music/Album/01 Gone.mp3']), null),
        );
        $read = [];
        $metadata = $this->createStub(MetadataContentReaderPortInterface::class);
        $metadata->method('readMetadata')->willReturnCallback(static function (string $path) use (&$read): ExtractedMetadata {
            $read[] = $path;

            return (new ExtractedMetadata())->setTitle(pathinfo($path, PATHINFO_FILENAME))->setAlbum('Album')->setDuration(180.0);
        });
        $persisted = [];
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('persist')->willReturnCallback(static function (Song $song) use (&$persisted): void {
            $persisted[] = $song->getPath();
        });

        $this->handler($mediaFiles, songs: $songs, metadata: $metadata)($message);

        self::assertSame(['/music/Album/02 Here.mp3'], $persisted);
        self::assertNotContains('/music/Album/01 Gone.mp3', $read, 'A gone file is not read, not even for the album title.');
    }

    public function testAMovieImportWithItsFileGoneDoesNotThrow(): void
    {
        $message = new FilesDiscovered(Uuid::v7(), 'movie', '/movies/Gone Movie', [
            $this->observedFile(new DiscoveredFile('/movies/Gone Movie/movie.mkv', 'Gone Movie/movie.mkv', 'mkv', 1_000_000, 1_700_000_000, 'hash-movie')),
        ]);
        $mediaFiles = $this->observedMediaFiles($this->createStub(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturn(['/movies/Gone Movie/movie.mkv' => null]);
        $movies = $this->createMock(MovieRepositoryInterface::class);
        $movies->expects($this->never())->method('persist');
        $videos = $this->createMock(VideoRepositoryInterface::class);
        $videos->expects($this->never())->method('save');

        $this->handler($mediaFiles, movies: $movies, videos: $videos)($message);
    }

    /**
     * The scan indexed the files before it queued their import. An import that finds a file gone
     * marks its retained index row unavailable, so that the next incremental scan publishes it
     * when it comes back unchanged instead of skipping it as an available source.
     */
    public function testAnImportMarksMissingIndexedFilesUnavailableForMusicAndMovies(): void
    {
        $messages = [
            $this->music($this->file('/music/Album/01 Gone.mp3', 'hash-gone'), $this->file('/music/Album/02 Here.mp3', 'hash-here')),
            new FilesDiscovered(Uuid::v7(), 'movie', '/movies/Gone Movie', [
                $this->observedFile(new DiscoveredFile('/movies/Gone Movie/movie.mkv', 'Gone Movie/movie.mkv', 'mkv', 1_000_000, 1_700_000_000, 'hash-movie')),
            ]),
        ];

        foreach ($messages as $message) {
            $paths = array_map(static fn (DiscoveredFile $file): string => $file->absolutePath, $message->files);
            $mediaFiles = $this->observedMediaFiles($this->createMock(LibraryMediaFilesInterface::class));
            $mediaFiles->expects($this->once())->method('markMissingUnavailable')
                ->with($message->libraryId, $paths)
                ->willReturn([$paths[0] => null]);

            $this->handler($mediaFiles)($message);
        }
    }

    /**
     * The drive of these files is not connected. The song that plays from one of them keeps its
     * availability, and the failed import runs again. No title plays from the other one, so its
     * index row is freed for the next scan.
     */
    public function testAnImportKeepsATitleWhoseFolderIsInDoubtAndImportsTheFilesThatAreThere(): void
    {
        $message = $this->music(
            $this->file('/music/Album/01 Known.mp3', 'hash-known'),
            $this->file('/music/Album/02 New.mp3', 'hash-new'),
            $this->file('/music/Album/03 Here.mp3', 'hash-here'),
        );
        $mediaFiles = $this->observedMediaFiles($this->createMock(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturn([
            '/music/Album/01 Known.mp3' => '/music/Album',
            '/music/Album/02 New.mp3' => '/music/Album',
        ]);
        $mediaFiles->expects($this->once())->method('markUnavailable')->with($message->libraryId, ['/music/Album/02 New.mp3']);
        $persisted = [];
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('findByPathsInLibrary')->willReturnCallback(static fn (Uuid $libraryId, array $paths): array => array_intersect_key(
            ['/music/Album/01 Known.mp3' => Song::create(Uuid::v7(), 'Known', '/music/Album/01 Known.mp3', 1_000_000, 'audio/mpeg', hash: 'hash-known')],
            array_fill_keys($paths, true),
        ));
        $songs->method('persist')->willReturnCallback(static function (Song $song) use (&$persisted): void {
            $persisted[] = $song->getPath();
        });

        try {
            $this->handler($mediaFiles, songs: $songs)($message);
            self::fail('The import must fail for the known title.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Failed to process 1 file(s): /music/Album/01 Known.mp3: The folder /music/Album is empty or cannot be read.',
                $failure->getMessage(),
            );
        }
        self::assertSame(['/music/Album/03 Here.mp3'], $persisted);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAMovieImportWhoseFolderIsInDoubtFailsOnlyForAKnownVideo(bool $known): void
    {
        $path = '/movies/Heat/Heat.mkv';
        $message = new FilesDiscovered(Uuid::v7(), 'movie', '/movies/Heat', [
            $this->observedFile(new DiscoveredFile($path, 'Heat/Heat.mkv', 'mkv', 1_000_000, 1_700_000_000, 'hash-heat')),
        ]);
        $mediaFiles = $this->observedMediaFiles($this->createMock(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturn([$path => '/movies/Heat']);
        $mediaFiles->expects($known ? $this->never() : $this->once())->method('markUnavailable')->with($message->libraryId, [$path]);
        $videos = $this->createMock(VideoRepositoryInterface::class);
        $videos->method('findByHash')->willReturn($known ? Video::create(path: $path, hash: 'hash-heat', duration: 10, height: 64, width: 64, videoBitrate: 1, framerate: 5) : null);
        $videos->expects($this->never())->method('save');

        if ($known) {
            $this->expectExceptionMessage('Failed to process 1 file(s): ' . $path . ': The folder /movies/Heat is empty or cannot be read.');
        }
        $this->handler($mediaFiles, videos: $videos)($message);
    }

    /**
     * A delete with files that claims the library while an import runs stops it at its next
     * write: the songs already committed stay, and the files whose songs were not written go back
     * to the queue, to be imported once the delete ends.
     */
    public function testADeleteClaimedBetweenBatchWritesStopsTheRemainingWritesAndRequeuesTheirFiles(): void
    {
        $files = [];
        for ($track = 1; $track <= 52; $track++) {
            $files[] = $this->file(sprintf('/music/Album/%02d Track.mp3', $track), 'hash-' . $track);
        }
        $message = $this->music(...$files);
        $transaction = new PassThroughTransaction();
        $mediaFiles = $this->observedMediaFiles($this->createMock(LibraryMediaFilesInterface::class));
        $mediaFiles->method('markMissingUnavailable')->willReturn([]);
        // Free during album resolution and the first song batch; claimed before the second batch.
        $mediaFiles->expects($this->once())->method('isHeldByDelete')->willReturn(false);
        $mediaFiles->expects($this->exactly(3))->method('isHeldByDeleteForImport')
            ->with($message->libraryId)
            ->willReturnCallback(static function () use ($transaction): bool {
                self::assertTrue($transaction->active, 'The write checks the claim inside its own transaction.');

                return $transaction->runs === 3;
            });
        $persisted = [];
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('persist')->willReturnCallback(static function (Song $song) use (&$persisted, $transaction): void {
            self::assertTrue($transaction->active, 'Songs are written inside the transaction that checked the claim.');
            $persisted[] = $song->getPath();
        });
        $dispatched = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(
            /** @param array<StampInterface> $stamps */
            static function (object $command, array $stamps = []) use (&$dispatched): Envelope {
                $dispatched[] = [$command, $stamps];

                return new Envelope($command);
            },
        );

        $this->handler($mediaFiles, songs: $songs, bus: $bus, transaction: $transaction)($message);

        $firstBatch = array_slice($files, 0, 50);
        self::assertSame(array_map(static fn (DiscoveredFile $file): string => $file->absolutePath, $firstBatch), $persisted);
        self::assertCount(1, $dispatched, 'Only the requeue is dispatched; the cover waits for the import to finish.');
        [$requeued, $stamps] = $dispatched[0];
        self::assertEquals(new FilesDiscovered($message->libraryId, 'music', '/music/Album', array_slice($files, 50)), $requeued);
        self::assertSame(['async'], $this->stamp($stamps, TransportNamesStamp::class)->getTransportNames());
        self::assertGreaterThan(0, $this->stamp($stamps, DelayStamp::class)->getDelay());
    }

    private function handler(
        LibraryMediaFilesInterface $mediaFiles,
        ?AlbumPortInterface $albums = null,
        ?SongPortInterface $songs = null,
        ?MetadataContentReaderPortInterface $metadata = null,
        ?MovieRepositoryInterface $movies = null,
        ?VideoRepositoryInterface $videos = null,
        ?MessageBusInterface $bus = null,
        ?PassThroughTransaction $transaction = null,
    ): FilesDiscoveredHandler {
        if ($albums === null) {
            $albums = $this->createStub(AlbumPortInterface::class);
            $albums->method('findByTitleAndLibrary')->willReturn(Album::create(Uuid::v7(), 'Album', 'Studio'));
        }
        if ($metadata === null) {
            $metadata = $this->createStub(MetadataContentReaderPortInterface::class);
            $metadata->method('readMetadata')->willReturn((new ExtractedMetadata())->setTitle('One')->setAlbum('Album')->setDuration(180.0));
        }
        if ($bus === null) {
            $bus = $this->createStub(MessageBusInterface::class);
            $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        }

        $videoIngestLogger = new NullLogger();
        $videoIngestTransaction = $transaction ?? new PassThroughTransaction();
        return new FilesDiscoveredHandler(
            $albums,
            $this->createStub(GenrePortInterface::class),
            $songs ?? $this->createStub(SongPortInterface::class),
            $metadata,
            $bus,
            $this->createStub(LyricsFetchRequestInterface::class),
            $this->createStub(AlbumMatchRequestInterface::class),
            $videoIngestLogger,
            $mediaFiles,
            $videoIngestTransaction,
            audioProbe: $this->audioProbeStub(),
            artistIdentities: $this->artistIdentitiesStub(),
            artistSyncs: $this->createStub(ArtistSyncRequestInterface::class),
            ingests: [new VideoLibraryIngest(
                new VideoFileIngest(
                    $videos ?? $this->createStub(VideoRepositoryInterface::class),
                    new FFprobeAdapter(new JsonEncoder()),
                    $mediaFiles,
                    $videoIngestTransaction,
                    $videoIngestLogger,
                ),
                $this->movieIngest($movies ?? $this->createStub(MovieRepositoryInterface::class), $videos ?? $this->createStub(VideoRepositoryInterface::class), $mediaFiles),
                $this->unusedTvIngest(),
                $this->createStub(VideoMatchRequestInterface::class),
                $videoIngestLogger,
            )],
        );
    }

    private function music(DiscoveredFile ...$files): FilesDiscovered
    {
        return new FilesDiscovered(Uuid::v7(), 'music', '/music/Album', array_values($files));
    }

    private function file(string $path, string $hash): DiscoveredFile
    {
        return $this->observedFile(new DiscoveredFile($path, 'Album/' . basename($path), 'mp3', 1_000_000, 1_700_000_000, $hash));
    }

    /**
     * @template T of StampInterface
     *
     * @param array<StampInterface> $stamps
     * @param class-string<T>       $class
     *
     * @return T
     */
    private function stamp(array $stamps, string $class): StampInterface
    {
        foreach ($stamps as $stamp) {
            if ($stamp instanceof $class) {
                return $stamp;
            }
        }

        self::fail(sprintf('The re-queued import carries no %s.', $class));
    }
}
