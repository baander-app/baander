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
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Lyrics\Application\Command\FetchLyricsCommand;
use App\Lyrics\Application\Port\LyricsFetchRequestInterface;
use App\Lyrics\Application\Service\LyricsFetchRequester;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\DiscoveredFileObservations;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Ingest asks the Lyrics context for one fetch per track it created or repaired, and
 * only once the songs are committed, so the asynchronous fetch can find them.
 */
final class FilesDiscoveredLyricsRequestTest extends TestCase
{
    use DiscoveredFileObservations;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-lyrics-request-' . bin2hex(random_bytes(6));
        if (!mkdir($this->directory) && !is_dir($this->directory)) {
            self::fail('Cannot create the music directory fixture.');
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testTwoNewTracksRequestTwoFetchesAfterTheIngestCommits(): void
    {
        $state = $this->state();
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one'), $this->file('02 Two.mp3', 'hash-two')));

        self::assertSame(['song persisted', 'song persisted', 'songs flushed', 'genres flushed', 'lyrics requested'], $state->events);
        self::assertSame($this->ids($state->visibleSongs), $state->requests[0]);
    }

    public function testTrackWithSidecarLrcFileRequestsNoFetch(): void
    {
        file_put_contents($this->directory . '/01 One.lrc', "[00:01.00]Sidecar line\n");
        $state = $this->state();
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one'), $this->file('02 Two.mp3', 'hash-two')));

        [$withSidecar, $withoutLyrics] = $state->visibleSongs;
        self::assertSame("[00:01.00]Sidecar line\n", $withSidecar->getLyrics());
        self::assertSame([$withoutLyrics->getId()->toString()], $state->requests[0]);
    }

    public function testRescanOfACreditedTrackRequestsNothing(): void
    {
        $state = $this->state();
        $state->visibleSongs[] = $this->existingSong('01 One.mp3', 'hash-one');
        $state->creditedSongs[] = $state->visibleSongs[0]->getId()->toString();
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->never())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one')));

        self::assertCount(1, $state->visibleSongs, 'The rescan creates no track.');
    }

    public function testRescanGivesATrackWithoutLyricsTheFileAddedBesideIt(): void
    {
        file_put_contents($this->directory . '/01 One.lrc', "[00:01.00]Added later\n");
        $state = $this->state();
        $song = $state->visibleSongs[] = $this->existingSong('01 One.mp3', 'hash-one');
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->never())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one')));

        self::assertSame("[00:01.00]Added later\n", $song->getLyrics());
        self::assertContains('song persisted', $state->events);
    }

    public function testRescanTakesAChangedLyricsFile(): void
    {
        $file = $this->file('01 One.mp3', 'hash-one');
        $state = $this->state();
        $song = $state->visibleSongs[] = $this->existingSong('01 One.mp3', 'hash-one');
        $handler = $this->handler($state, $this->createStub(LyricsFetchRequestInterface::class));
        file_put_contents($this->directory . '/01 One.lrc', "[00:01.00]First line\n");
        $handler($this->message($file));

        file_put_contents($this->directory . '/01 One.lrc', "[00:02.00]First line, on time\n");
        $handler($this->message($file));

        self::assertSame("[00:02.00]First line, on time\n", $song->getLyrics());
    }

    public function testRescanKeepsLyricsThatWereEdited(): void
    {
        file_put_contents($this->directory . '/01 One.lrc', "[00:01.00]From the file\n");
        $state = $this->state();
        $song = $state->visibleSongs[] = $this->existingSong('01 One.mp3', 'hash-one');
        $song->updateMetadata(lyrics: 'Corrected by hand');

        $this->handler($state, $this->createStub(LyricsFetchRequestInterface::class))($this->message($this->file('01 One.mp3', 'hash-one')));

        self::assertSame('Corrected by hand', $song->getLyrics());
    }

    public function testABlankLyricsFileIsNoLyrics(): void
    {
        file_put_contents($this->directory . '/01 One.lrc', " \r\n");
        $state = $this->state();
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one')));

        self::assertNull($state->visibleSongs[0]->getLyrics());
    }

    public function testRescanThatCreditsAnUncreditedTrackRequestsItsLyrics(): void
    {
        $state = $this->state();
        $state->visibleSongs[] = $this->existingSong('01 One.mp3', 'hash-one');
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');

        $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one')));

        self::assertCount(1, $state->visibleSongs, 'The rescan creates no track.');
        self::assertSame($this->ids($state->visibleSongs), $state->requests[0]);
    }

    public function testFailedSongFlushRequestsNothing(): void
    {
        $state = $this->state();
        $failure = new RuntimeException('Song flush failed');
        $state->flushFailure = $failure;
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->never())->method('requestFetch');

        try {
            $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one')));
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);

            return;
        }
        self::fail('The flush failure must reach Messenger.');
    }

    public function testCommittedTracksAreRequestedBeforeAFailedFileIsReported(): void
    {
        $state = $this->state();
        $state->persistFailures = ['hash-two' => new RuntimeException('Song write failed')];
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');

        try {
            $this->handler($state, $lyrics)($this->message($this->file('01 One.mp3', 'hash-one'), $this->file('02 Two.mp3', 'hash-two')));
            self::fail('The failed file must be reported.');
        } catch (RuntimeException $actual) {
            self::assertStringContainsString('Failed to process 1 file(s)', $actual->getMessage());
        }

        self::assertCount(1, $state->visibleSongs);
        self::assertSame($this->ids($state->visibleSongs), $state->requests[0]);
    }

    public function testEachCommittedBatchRequestsItsOwnTracks(): void
    {
        $state = $this->state();
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->exactly(2))->method('requestFetch');
        $files = array_map(
            fn (int $track): DiscoveredFile => $this->file(sprintf('%02d Track.mp3', $track), 'hash-' . $track),
            range(1, 51),
        );

        $this->handler($state, $lyrics)($this->message(...$files));

        self::assertCount(50, $state->requests[0]);
        self::assertCount(1, $state->requests[1]);
        self::assertSame($this->ids($state->visibleSongs), [...$state->requests[0], ...$state->requests[1]]);
    }

    /**
     * With automatic fetching on, the fetches of one import queue behind each other at
     * LRCLIB's pace, also from one committed batch to the next, and each is marked as queued.
     */
    public function testTheFetchesOfOneImportAreQueuedThreeSecondsApartAcrossItsBatches(): void
    {
        $state = $this->state();
        $queued = [];
        $lyricsBus = $this->createStub(MessageBusInterface::class);
        $lyricsBus->method('dispatch')->willReturnCallback(static function (FetchLyricsCommand $fetch, array $stamps) use (&$queued): Envelope {
            return $queued[] = new Envelope($fetch, $stamps);
        });
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn(true);
        $files = array_map(
            fn (int $track): DiscoveredFile => $this->file(sprintf('%02d Track.mp3', $track), 'hash-' . $track),
            range(1, 51),
        );

        $this->handler($state, new LyricsFetchRequester($settings, $lyricsBus, new MockClock()))($this->message(...$files));

        self::assertSame($this->ids($state->visibleSongs), array_map(
            static fn (Envelope $envelope): string => $envelope->getMessage()->getSongId()->toString(),
            $queued,
        ));
        self::assertSame(range(0, 150_000, 3000), array_map(
            static fn (Envelope $envelope): ?int => $envelope->last(DelayStamp::class)?->getDelay(),
            $queued,
        ));
        foreach ($queued as $envelope) {
            self::assertTrue($envelope->getMessage()->isQueued());
        }
    }

    public function testFailedRequestIsLoggedAndRetriedWithTheNextFlush(): void
    {
        $state = $this->state();
        $state->requestFailures = 1;
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->exactly(2))->method('requestFetch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Could not request lyrics'),
            $this->callback(static fn (array $context): bool => $context['count'] === 50
                && count($context['song_ids']) === 50
                && $context['exception'] instanceof RuntimeException),
        );
        $files = array_map(
            fn (int $track): DiscoveredFile => $this->file(sprintf('%02d Track.mp3', $track), 'hash-' . $track),
            range(1, 51),
        );

        $this->handler($state, $lyrics, $logger)($this->message(...$files));

        self::assertCount(51, $state->visibleSongs);
        self::assertSame($this->ids($state->visibleSongs), $state->requests[0], 'The second flush asks again for the first batch.');
    }

    public function testFailedLastRequestIsLoggedAndIngestStillCompletes(): void
    {
        $state = $this->state();
        $state->requestFailures = 1;
        $lyrics = $this->lyricsFetch($state);
        $lyrics->expects($this->once())->method('requestFetch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Could not request lyrics'),
            $this->callback(fn (array $context): bool => $context['song_ids'] === $this->ids($state->visibleSongs)),
        );

        $this->handler($state, $lyrics, $logger)($this->message($this->file('01 One.mp3', 'hash-one'), $this->file('02 Two.mp3', 'hash-two')));

        self::assertSame(['song persisted', 'song persisted', 'songs flushed', 'genres flushed'], $state->events);
    }

    private function handler(\stdClass $state, LyricsFetchRequestInterface $lyrics, ?LoggerInterface $logger = null): FilesDiscoveredHandler
    {
        $album = Album::create(Uuid::v7(), 'Test Album', 'Studio');
        $album->setCoverImage(Uuid::v7());
        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('findByTitleAndLibrary')->willReturn($album);

        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('findByHash')->willReturnCallback(static function (string $hash) use ($state): ?Song {
            foreach ($state->visibleSongs as $song) {
                if ($song->getHash() === $hash) {
                    return $song;
                }
            }

            return null;
        });
        $songs->method('findFreshByUuid')->willReturnCallback(static fn (Uuid $id): ?Song => array_find(
            $state->visibleSongs,
            static fn (Song $song): bool => $song->getId()->equals($id),
        ));
        $songs->method('findCreditedSongIds')->willReturnCallback(static fn (array $songIds): array => array_intersect(
            array_map(static fn (Uuid $id): string => $id->toString(), $songIds),
            $state->creditedSongs,
        ) |> array_values(...));
        $songs->method('persist')->willReturnCallback(static function (Song $song) use ($state): void {
            $failure = $state->persistFailures[$song->getHash()] ?? null;
            if ($failure !== null) {
                throw $failure;
            }
            $state->pendingSongs[] = $song;
            $state->events[] = 'song persisted';
        });
        $songs->method('flush')->willReturnCallback(static function () use ($state): void {
            if ($state->flushFailure !== null) {
                throw $state->flushFailure;
            }
            $state->visibleSongs = [...$state->visibleSongs, ...$state->pendingSongs];
            $state->pendingSongs = [];
            $state->events[] = 'songs flushed';
        });

        $genres = $this->createStub(GenrePortInterface::class);
        $genres->method('flush')->willReturnCallback(static function () use ($state): void {
            $state->events[] = 'genres flushed';
        });

        $metadata = $this->createStub(MetadataContentReaderPortInterface::class);
        $metadata->method('readMetadata')->willReturnCallback(
            static fn (string $path): ExtractedMetadata => (new ExtractedMetadata())
                ->setTitle(pathinfo($path, PATHINFO_FILENAME))
                ->setAlbum('Test Album')
                ->setArtist('Test Artist')
                ->setDuration(180.0),
        );

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $videoIngestLogger = $logger ?? new NullLogger();
        $videoIngestMedia = $this->observedMediaFiles($this->createStub(LibraryMediaFilesInterface::class));
        $videoIngestTransaction = new PassThroughTransaction();
        return new FilesDiscoveredHandler(
            $albums,
            $genres,
            $songs,
            $metadata,
            $bus,
            $lyrics,
            $this->createStub(AlbumMatchRequestInterface::class),
            $videoIngestLogger,
            $videoIngestMedia,
            $videoIngestTransaction,
            audioProbe: $this->audioProbeStub(),
            artistIdentities: $this->artistIdentitiesStub(),
            artistSyncs: $this->createStub(ArtistSyncRequestInterface::class),
            ingests: [new VideoLibraryIngest(
                new VideoFileIngest(
                    $this->createStub(VideoRepositoryInterface::class),
                    new FFprobeAdapter(new JsonEncoder()),
                    $videoIngestMedia,
                    $videoIngestTransaction,
                    $videoIngestLogger,
                ),
                $this->movieIngest($this->createStub(MovieRepositoryInterface::class), $this->createStub(VideoRepositoryInterface::class), $videoIngestMedia),
                $this->unusedTvIngest(),
                $this->createStub(VideoMatchRequestInterface::class),
                $videoIngestLogger,
            )],
        );
    }

    /** @return LyricsFetchRequestInterface&MockObject */
    private function lyricsFetch(\stdClass $state): LyricsFetchRequestInterface
    {
        $lyrics = $this->createMock(LyricsFetchRequestInterface::class);
        $lyrics->method('requestFetch')->willReturnCallback(static function (Uuid ...$songIds) use ($state): void {
            $visible = array_map(static fn (Song $song): string => $song->getId()->toString(), $state->visibleSongs);
            $requested = array_map(static fn (Uuid $id): string => $id->toString(), $songIds);
            self::assertSame([], array_diff($requested, $visible), 'Every requested song must already be committed.');
            if ($state->requestFailures > 0) {
                --$state->requestFailures;

                throw new RuntimeException('Redis is down');
            }
            $state->requests[] = $requested;
            $state->events[] = 'lyrics requested';
        });

        return $lyrics;
    }

    private function state(): \stdClass
    {
        return (object) [
            'pendingSongs' => [],
            'visibleSongs' => [],
            'creditedSongs' => [],
            'events' => [],
            'requests' => [],
            'persistFailures' => [],
            'flushFailure' => null,
            'requestFailures' => 0,
        ];
    }

    private function file(string $name, string $hash): DiscoveredFile
    {
        return $this->observedFile(new DiscoveredFile($this->directory . '/' . $name, 'Test Album/' . $name, 'mp3', 1_000_000, 1_700_000_000, $hash));
    }

    private function message(DiscoveredFile ...$files): FilesDiscovered
    {
        return new FilesDiscovered(Uuid::v7(), 'music', $this->directory, array_values($files));
    }

    /** A track an earlier scan imported, with the technical fields its probe gave. */
    private function existingSong(string $name, string $hash): Song
    {
        return Song::create(album: Uuid::v7(), title: 'Existing', path: $this->directory . '/' . $name, size: 1_000_000, mimeType: 'audio/mpeg', hash: $hash,
            codec: 'flac', containerFormat: 'flac', streamIndex: 0);
    }

    /**
     * @param list<Song> $songs
     * @return list<string>
     */
    private function ids(array $songs): array
    {
        return array_map(static fn (Song $song): string => $song->getId()->toString(), $songs);
    }
}
