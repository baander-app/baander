<?php

declare(strict_types=1);

namespace App\Tests\Unit\Lyrics\Application\CommandHandler;

use App\Catalog\Application\Port\SongLookupInterface;
use App\Lyrics\Application\Command\ApplyLyricsCommand;
use App\Lyrics\Application\CommandHandler\ApplyLyricsHandler;
use App\Lyrics\Application\DTO\LrclibRejected;
use App\Lyrics\Application\DTO\LrclibResult;
use App\Lyrics\Application\DTO\LrclibUnavailable;
use App\Lyrics\Application\Exception\LyricsProviderUnavailableException;
use App\Lyrics\Application\Port\LrclibClientInterface;
use App\Lyrics\Domain\Model\Lyrics;
use App\Lyrics\Domain\Repository\LyricsRepositoryInterface;
use App\Lyrics\Infrastructure\Service\LyricsService;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ApplyLyricsHandlerTest extends TestCase
{
    private LrclibClientInterface&MockObject $lrclib;
    private LyricsRepositoryInterface&MockObject $lyrics;
    private SongLookupInterface&Stub $songs;
    private ApplyLyricsHandler $handler;

    protected function setUp(): void
    {
        $this->lrclib = $this->createMock(LrclibClientInterface::class);
        $this->lyrics = $this->createMock(LyricsRepositoryInterface::class);
        $this->songs = $this->createStub(SongLookupInterface::class);
        $this->handler = $this->handlerFor($this->lyrics);
    }

    private function handlerFor(LyricsRepositoryInterface $repository): ApplyLyricsHandler
    {
        return new ApplyLyricsHandler($this->lrclib, new LyricsService(new NullLogger(), $repository, $this->songs), $repository, new NullLogger());
    }

    public function testStoresTheResultForASongWithoutLyrics(): void
    {
        $songId = Uuid::v7();
        $this->lyrics->method('findBySongId')->willReturn(null);
        $this->lrclib->expects($this->once())->method('getById')->with(912345)
            ->willReturn(new LrclibResult(912345, 'Song', 'Artist', 'Album', 200.0, false, 'Applied lyrics', '[00:01.00] Applied lyrics'));
        $this->lyrics->expects($this->once())->method('add')->with($this->isInstanceOf(Lyrics::class))->willReturn(true);

        $stored = ($this->handler)(new ApplyLyricsCommand(912345, $songId));

        $this->assertTrue($stored->getSongId()->equals($songId));
        $this->assertSame('Applied lyrics', $stored->getLyrics());
        $this->assertSame('[00:01.00] Applied lyrics', $stored->getSyncedLyrics());
        $this->assertSame('lrclib', $stored->getSource());
        $this->assertSame(912345, $stored->getLrclibId());
    }

    public function testASongThatHasLyricsIsAConflictAndKeepsThem(): void
    {
        $songId = Uuid::v7();
        $this->lyrics->method('findBySongId')->willReturn(Lyrics::create($songId, 'Existing lyrics', 'embedded'));
        $this->lrclib->expects($this->never())->method('getById');
        $this->lyrics->expects($this->never())->method('add');

        $conflict = $this->conflictOf(fn() => ($this->handler)(new ApplyLyricsCommand(912345, $songId)));

        $this->assertSame('The song already has lyrics.', $conflict->getMessage());
        $this->assertSame('song_has_lyrics', $conflict->details['reason'] ?? null);
    }

    /** The result would never be shown, since a song's own lyrics go first. */
    public function testASongWithLyricsOfItsOwnIsAConflict(): void
    {
        $this->songs->method('findLyrics')->willReturn("From the file\n");
        $this->lrclib->expects($this->never())->method('getById');
        $this->lyrics->expects($this->never())->method('add');

        $conflict = $this->conflictOf(fn() => ($this->handler)(new ApplyLyricsCommand(912345, Uuid::v7())));

        $this->assertSame('song_has_lyrics', $conflict->details['reason'] ?? null);
    }

    /** A fetch stored lyrics for the song after the check: the apply still answers the conflict. */
    #[AllowMockObjectsWithoutExpectations]
    public function testLosingTheRaceToAConcurrentFetchIsAConflictAndKeepsTheStoredLyrics(): void
    {
        $songId = Uuid::v7();
        $repository = $this->inMemoryRepository();
        $stored = Lyrics::create($songId, 'Fetched meanwhile', 'lrclib', lrclibId: 777);
        $this->lrclib->expects($this->once())->method('getById')->with(912345)
            ->willReturnCallback(static function () use ($repository, $stored): LrclibResult {
                $repository->add($stored);

                return new LrclibResult(912345, 'Song', 'Artist', 'Album', 200.0, false, 'Applied lyrics', null);
            });

        $conflict = $this->conflictOf(
            fn() => $this->handlerFor($repository)(new ApplyLyricsCommand(912345, $songId)),
        );

        $this->assertSame('The song already has lyrics.', $conflict->getMessage());
        $this->assertSame('song_has_lyrics', $conflict->details['reason'] ?? null);

        $this->assertSame($stored, $repository->findBySongId($songId));
    }

    /** The same recording on an album and a compilation, or in two libraries, shares one LRCLIB record. */
    #[AllowMockObjectsWithoutExpectations]
    public function testAResultAnotherSongHasIsStoredForASongWithoutLyricsToo(): void
    {
        $otherSong = Uuid::v7();
        $songId = Uuid::v7();
        $repository = $this->inMemoryRepository();
        $repository->add(Lyrics::create($otherSong, 'This was a triumph', 'lrclib', lrclibId: 912345));
        $this->lrclib->expects($this->once())->method('getById')->with(912345)
            ->willReturn(new LrclibResult(912345, 'Still Alive', 'GLaDOS', 'Portal', 175.0, false, 'This was a triumph', null));

        $stored = $this->handlerFor($repository)(new ApplyLyricsCommand(912345, $songId));

        $this->assertSame($stored, $repository->findBySongId($songId));
        $this->assertSame(912345, $stored->getLrclibId());
        $this->assertSame(912345, $repository->findBySongId($otherSong)?->getLrclibId());
    }

    public function testAnUnknownResultIsNotFound(): void
    {
        $this->lyrics->method('findBySongId')->willReturn(null);
        $this->lrclib->expects($this->once())->method('getById')->with(404404)->willReturn(null);
        $this->lyrics->expects($this->never())->method('add');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('LRCLIB has no lyrics with ID 404404.');

        ($this->handler)(new ApplyLyricsCommand(404404, Uuid::v7()));
    }

    public function testAnOutageIsReportedAsProviderUnavailable(): void
    {
        $this->lyrics->method('findBySongId')->willReturn(null);
        $this->lrclib->expects($this->once())->method('getById')->willReturn(new LrclibUnavailable('HTTP 502'));
        $this->lyrics->expects($this->never())->method('add');

        $this->expectException(LyricsProviderUnavailableException::class);

        ($this->handler)(new ApplyLyricsCommand(912345, Uuid::v7()));
    }

    /** A request LRCLIB refuses is the same conflict a per-song fetch reports for it. */
    public function testARejectedRequestIsAConflict(): void
    {
        $this->lyrics->method('findBySongId')->willReturn(null);
        $this->lrclib->expects($this->once())->method('getById')->willReturn(new LrclibRejected(400));
        $this->lyrics->expects($this->never())->method('add');

        $conflict = $this->conflictOf(fn() => ($this->handler)(new ApplyLyricsCommand(912345, Uuid::v7())));

        $this->assertSame('lrclib_rejected', $conflict->details['reason'] ?? null);
    }

    private function conflictOf(callable $apply): ConflictException
    {
        try {
            $apply();
        } catch (ConflictException $conflict) {
            return $conflict;
        }

        $this->fail('The apply must be a conflict.');
    }

    private function inMemoryRepository(): LyricsRepositoryInterface
    {
        return new class implements LyricsRepositoryInterface {
            /** @var array<string, Lyrics> */
            private array $bySong = [];

            public function add(Lyrics $lyrics): bool
            {
                $key = $lyrics->getSongId()->toString();
                if (isset($this->bySong[$key])) {
                    return false;
                }
                $this->bySong[$key] = $lyrics;

                return true;
            }

            public function save(Lyrics $lyrics): void
            {
                $this->bySong[$lyrics->getSongId()->toString()] = $lyrics;
            }

            public function findBySongId(Uuid $songId): ?Lyrics
            {
                return $this->bySong[$songId->toString()] ?? null;
            }

            public function songIdsWithLyrics(array $songIds): array
            {
                $requestedIds = array_map(static fn (Uuid $id): string => $id->toString(), $songIds);
                $requestedLyrics = array_intersect_key($this->bySong, array_flip($requestedIds));

                return array_fill_keys(array_keys($requestedLyrics), true);
            }

            public function delete(Lyrics $lyrics): void
            {
                unset($this->bySong[$lyrics->getSongId()->toString()]);
            }
        };
    }
}
