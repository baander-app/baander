<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity\Application\CommandHandler;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Application\Port\MovieActivityWritePortInterface;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RecordPlayHandlerTest extends TestCase
{
    private MediaActivityRepositoryInterface&MockObject $repository;
    private SongPlayRowsInterface&MockObject $plays;
    private RecordPlayHandler $handler;
    private Uuid $member;
    private Uuid $song;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(MediaActivityRepositoryInterface::class);
        $this->plays = $this->createMock(SongPlayRowsInterface::class);
        $writes = $this->createStub(MovieActivityWritePortInterface::class);
        $writes->method('run')->willReturnCallback(static fn (Uuid $member, Uuid $movie, callable $operation): mixed => $operation());
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
            }
        });
        $this->handler = new RecordPlayHandler($this->repository, $this->plays, $writes, $transaction);
        [$this->member, $this->song] = [Uuid::v4(), Uuid::v4()];
    }

    public function testAFirstPlayIsStoredWithItsCountAlbumAndArtist(): void
    {
        [$album, $artist] = [Uuid::v4(), Uuid::v4()];
        $this->locks([]);
        $this->plays->expects($this->once())->method('insertUnlessStored')->willReturnArgument(0);
        $this->repository->expects($this->never())->method('save');

        $activity = ($this->handler)(new RecordPlayCommand($this->member, $this->song, $album, $artist, platform: 'mobile', player: 'app'));

        self::assertSame(['play', 1, 'mobile', 'app'], [$activity->getActivityType(), $activity->getPlayCount(), $activity->getLastPlatform(), $activity->getLastPlayer()]);
        self::assertTrue($activity->getUserId()->equals($this->member));
        self::assertTrue($activity->getSongId()?->equals($this->song));
        self::assertTrue($activity->getAlbumId()?->equals($album));
        self::assertTrue($activity->getArtistId()?->equals($artist));
        self::assertNotNull($activity->getLastPlayedAt());
    }

    public function testALaterPlayRaisesTheCountOfTheLockedRow(): void
    {
        $existing = $this->played('web', 'browser');
        $this->locks([$existing]);
        $this->repository->expects($this->once())->method('save')->with($existing);
        $this->plays->expects($this->never())->method('insertUnlessStored');

        $activity = ($this->handler)(new RecordPlayCommand($this->member, $this->song, platform: 'desktop', player: 'vlc'));

        self::assertSame($existing, $activity);
        self::assertSame([2, 'desktop', 'vlc'], [$activity->getPlayCount(), $activity->getLastPlatform(), $activity->getLastPlayer()]);
    }

    /** An app reports a play from before the last one once it is online again. */
    public function testAnEarlierPlayCountsAndLeavesTheLastPlay(): void
    {
        $existing = $this->played('ios', 'phone');
        $lastPlayedAt = $existing->getLastPlayedAt();
        $this->locks([$existing]);
        $this->repository->expects($this->once())->method('save')->with($existing);

        ($this->handler)(new RecordPlayCommand($this->member, $this->song, platform: 'web', player: 'browser', playedAt: new DateTimeImmutable('-1 hour')));

        self::assertSame([2, $lastPlayedAt, 'ios', 'phone'], [$existing->getPlayCount(), $existing->getLastPlayedAt(), $existing->getLastPlatform(), $existing->getLastPlayer()]);
    }

    public function testAFirstPlayThatFindsAnotherSessionsRowRaisesThatOne(): void
    {
        $stored = $this->played('web', 'browser');
        $this->locks([], [$stored]);
        $this->plays->expects($this->once())->method('insertUnlessStored')->willReturn(null);
        $this->repository->expects($this->once())->method('save')->with($stored);

        self::assertSame(2, ($this->handler)(new RecordPlayCommand($this->member, $this->song))->getPlayCount());
    }

    public function testAMoviePlaySentAgainWithItsIdLeavesTheRowAsItIs(): void
    {
        $movie = Uuid::v4();
        $play = Uuid::v4();
        $stored = MediaActivity::create($this->member, 'play', movieId: $movie);
        $stored->recordPlay('tv', 'baander', playId: $play);
        $this->plays->expects($this->never())->method('lock');
        $this->repository->method('findForMovie')->willReturn($stored);
        $this->repository->expects($this->never())->method('save');

        self::assertSame(1, ($this->handler)(new RecordPlayCommand($this->member, movieId: $movie, playId: $play))->getPlayCount());
    }

    public function testAPlayGivesUpWhenTheRowKeepsAppearingAndVanishing(): void
    {
        $this->locks([], [], []);
        $this->plays->expects($this->exactly(3))->method('insertUnlessStored')->willReturn(null);
        $this->repository->expects($this->never())->method('save');

        $this->expectException(\RuntimeException::class);

        ($this->handler)(new RecordPlayCommand($this->member, $this->song));
    }

    public function testAPlayOfASongInAMovieIsTheSongsPlay(): void
    {
        $movie = Uuid::v4();
        $this->locks([]);
        $this->repository->expects($this->never())->method('findForMovie');
        $this->plays->expects($this->once())->method('insertUnlessStored')->willReturnArgument(0);

        $activity = ($this->handler)(new RecordPlayCommand($this->member, $this->song, movieId: $movie));

        self::assertTrue($activity->getSongId()?->equals($this->song));
        self::assertTrue($activity->getMovieId()?->equals($movie));
    }

    public function testAFirstPlayOfAMovieIsStored(): void
    {
        $movie = Uuid::v4();
        $this->repository->expects($this->once())->method('findForMovie')->with($this->member, $movie)->willReturn(null);
        $this->plays->expects($this->never())->method('lock');
        $this->repository->expects($this->once())->method('save');

        $activity = ($this->handler)(new RecordPlayCommand($this->member, movieId: $movie, platform: 'tv', player: 'kodi'));

        self::assertSame(['play', 1, 'tv'], [$activity->getActivityType(), $activity->getPlayCount(), $activity->getLastPlatform()]);
        self::assertNull($activity->getSongId());
        self::assertTrue($activity->getMovieId()?->equals($movie));
    }

    public function testALaterPlayOfAMovieRaisesItsCount(): void
    {
        $movie = Uuid::v4();
        $existing = MediaActivity::create($this->member, 'play', movieId: $movie);
        $this->plays->expects($this->never())->method('lock');
        $this->repository->expects($this->once())->method('findForMovie')->willReturn($existing);
        $this->repository->expects($this->once())->method('save')->with($existing);

        $activity = ($this->handler)(new RecordPlayCommand($this->member, movieId: $movie));

        self::assertSame($existing, $activity);
        self::assertSame([1, null, null], [$activity->getPlayCount(), $activity->getLastPlatform(), $activity->getLastPlayer()]);
    }

    public function testAPlayOfNothingIsRefused(): void
    {
        $this->plays->expects($this->never())->method('lock');
        $this->repository->expects($this->never())->method('save');

        $this->expectException(\InvalidArgumentException::class);

        ($this->handler)(new RecordPlayCommand($this->member));
    }

    /** @param list<MediaActivity> ...$reads what each locking read of the member's row returns, in order */
    private function locks(array ...$reads): void
    {
        $this->plays->expects(count($reads) |> $this->exactly(...))
            ->method('lock')
            ->with($this->song, [$this->member])
            ->willReturnCallback(function () use (&$reads): array {
                self::assertTrue($this->inTransaction, 'A row lock ends with its transaction.');
                $activities = array_shift($reads) ?? [];

                return $activities === [] ? [] : [$this->member->toString() => $activities[0]];
            });
    }

    private function played(string $platform, string $player): MediaActivity
    {
        $activity = MediaActivity::create($this->member, 'play', $this->song);
        $activity->recordPlay($platform, $player);

        return $activity;
    }
}
