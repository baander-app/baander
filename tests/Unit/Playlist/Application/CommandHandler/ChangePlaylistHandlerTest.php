<?php

declare(strict_types=1);

namespace App\Tests\Unit\Playlist\Application\CommandHandler;

use App\Playlist\Application\Command\ChangePlaylistCommand;
use App\Playlist\Application\CommandHandler\ChangePlaylistHandler;
use App\Playlist\Application\DTO\PlaylistChange;
use App\Playlist\Application\Exception\PlaylistLimitReachedException;
use App\Playlist\Application\Exception\PlaylistWriteConflictException;
use App\Playlist\Application\PlaylistLimits;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Model\PlaylistSong;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** The playlist holds the songs a, b, c and d, of which the acting member cannot see b; e is a visible song outside it. */
final class ChangePlaylistHandlerTest extends TestCase
{
    private const array HIDDEN = ['b', 'hidden'];

    private PlaylistRepositoryInterface&MockObject $playlists;

    private Playlist $playlist;

    private Uuid $owner;

    private Uuid $collaborator;

    /** @var array<string, Uuid> */
    private array $songs = [];

    protected function setUp(): void
    {
        $this->playlists = $this->createMock(PlaylistRepositoryInterface::class);
        $this->owner = new Uuid();
        $this->collaborator = new Uuid();
        $this->playlist = $this->storedPlaylist();
    }

    /** @return iterable<string, array{array{songs?: list<string>, removed?: list<int>, added?: list<string>}, list<string>}> */
    public static function songChanges(): iterable
    {
        yield 'a replacement leaves the hidden song behind the given ones' => [['songs' => ['d', 'a', 'd', 'hidden']], ['d', 'a', 'b']];
        yield 'a replacement without songs keeps the hidden song' => [['songs' => []], ['b']];
        yield 'places count the visible songs' => [['removed' => [1]], ['a', 'b', 'd']];
        yield 'places are those before the first removal' => [['removed' => [0, 1, 1]], ['b', 'd']];
        yield 'additions go to the end, each once' => [['added' => ['e', 'e', 'hidden', 'a']], ['a', 'b', 'c', 'd', 'e']];
        yield 'removals come before additions' => [['removed' => [0], 'added' => ['e', 'a']], ['b', 'c', 'd', 'e', 'a']];
    }

    /**
     * @param array{songs?: list<string>, removed?: list<int>, added?: list<string>} $change
     * @param list<string>                                                           $expected
     */
    #[DataProvider('songChanges')]
    public function testSongsChangeAsOneWhole(array $change, array $expected): void
    {
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->once())->method('save')->with($this->playlist);

        $this->change($this->owner, new PlaylistChange(
            songs: isset($change['songs']) ? $this->ids($change['songs']) : null,
            removedPlaces: $change['removed'] ?? [],
            addedSongs: $this->ids($change['added'] ?? []),
        ));

        self::assertSame($expected, $this->contents());
        self::assertSame(array_keys($expected), array_map(static fn (PlaylistSong $song): int => $song->getPosition(), $this->playlist->getSongs()));
    }

    public function testTheOwnerChangesTheFactsAndAnEmptyDescriptionRemovesIt(): void
    {
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->once())->method('save');

        $this->change($this->owner, new PlaylistChange('Evening', '', true));

        self::assertSame(['Evening', null, true], [$this->playlist->getName(), $this->playlist->getDescription(), $this->playlist->isPublic()]);
        self::assertTrue($this->playlist->isCollaborative());
        self::assertSame(['a', 'b', 'c', 'd'], $this->contents());
    }

    public function testAChangeToWhatThePlaylistAlreadyIsWritesNothing(): void
    {
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->never())->method('save');

        $this->change($this->collaborator, new PlaylistChange('Morning', 'First light', false, addedSongs: $this->ids(['a'])));
    }

    /** @return iterable<string, array{PlaylistChange, 'collaborator'|'former collaborator'|'stranger', class-string<\Throwable>}> */
    public static function refusals(): iterable
    {
        yield 'a collaborator renames' => [new PlaylistChange(name: 'Mine now', removedPlaces: [0]), 'collaborator', AccessDeniedException::class];
        yield 'songs while collaboration is off' => [new PlaylistChange(removedPlaces: [0]), 'former collaborator', AccessDeniedException::class];
        yield 'a stranger learns nothing' => [new PlaylistChange(removedPlaces: [0]), 'stranger', NotFoundException::class];
        yield 'a place that only a hidden song could fill' => [new PlaylistChange(removedPlaces: [0, 3]), 'collaborator', NotFoundException::class];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusals')]
    public function testARefusedChangeSavesNothing(PlaylistChange $change, string $actor, string $refusal): void
    {
        if ($actor === 'former collaborator') {
            $this->playlist->updateMetadata('Morning', 'First light', false, false);
        }
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->never())->method('save');

        $this->expectException($refusal);
        $this->change($actor === 'stranger' ? new Uuid() : $this->collaborator, $change);
    }

    public function testTheSongsOfASmartPlaylistStayAsTheyAreEvenForItsOwner(): void
    {
        $this->playlist = Playlist::create('Nineties', $this->owner, isSmart: true);
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->once())->method('save');

        $this->change($this->owner, new PlaylistChange(name: 'The nineties'));
        $this->expectException(AccessDeniedException::class);
        $this->change($this->owner, new PlaylistChange(addedSongs: $this->ids(['e'])));
    }

    public function testAPlaylistTakesNoSongBeyondItsLimit(): void
    {
        $songs = array_fill(0, PlaylistLimits::SONGS_PER_PLAYLIST, null);
        $this->playlist->setSongs(array_map(static fn (): Uuid => new Uuid(), $songs));
        $this->playlists->method('findByPublicId')->willReturn($this->playlist);
        $this->playlists->expects($this->never())->method('save');

        $this->expectException(PlaylistLimitReachedException::class);
        $this->change($this->owner, new PlaylistChange(addedSongs: $this->ids(['e'])));
    }

    public function testAChangeThatAnotherWriterOvertookRemovesTheSongsItMeantFromThePlaylistAsItIsThen(): void
    {
        $overtaken = $this->playlist;
        $this->playlist = $this->storedPlaylist();
        $this->playlist->setSongs($this->ids(['d', 'a', 'c']));
        $this->playlists->method('findByPublicId')->willReturn($overtaken, $this->playlist);
        $this->playlists->expects($this->exactly(2))->method('save')
            ->willReturnCallback(static fn (Playlist $saved) => $saved === $overtaken ? throw new PlaylistWriteConflictException() : null);

        $this->change($this->owner, new PlaylistChange(removedPlaces: [0], addedSongs: $this->ids(['e'])));

        self::assertSame(['d', 'c', 'e'], $this->contents());
    }

    public function testAChangeOvertakenAgainAndAgainIsRefused(): void
    {
        $this->playlists->method('findByPublicId')->willReturnCallback($this->storedPlaylist(...));
        $this->playlists->expects($this->exactly(3))->method('save')->willThrowException(new PlaylistWriteConflictException());

        $this->expectException(PlaylistWriteConflictException::class);
        $this->change($this->owner, new PlaylistChange(name: 'Evening'));
    }

    private function storedPlaylist(): Playlist
    {
        $songs = $this->ids(['a', 'b', 'c', 'd']);
        $entries = array_map(static fn (Uuid $song, int $position): PlaylistSong => new PlaylistSong($song, $position), $songs, array_keys($songs));

        return Playlist::reconstitute(
            new Uuid(),
            new PublicId(),
            $this->owner,
            'Morning',
            'First light',
            isPublic: false,
            isCollaborative: true,
            isSmart: false,
            smartRules: [],
            createdAt: new \DateTimeImmutable(),
            updatedAt: new \DateTimeImmutable(),
            songs: $entries,
            collaboratorIds: [$this->collaborator],
        );
    }

    private function change(Uuid $actor, PlaylistChange $change): void
    {
        $scope = LibraryReadScope::restricted([new Uuid()]);
        $hidden = $this->ids(self::HIDDEN);
        $visibility = $this->createStub(PlaylistSongVisibilityInterface::class);
        $visibility->method('visibleSongs')->willReturnCallback(static fn (array $songs): array => array_filter(
            array_unique($songs),
            static fn (Uuid $song): bool => !in_array($song, $hidden, false),
        ) |> array_values(...));

        new ChangePlaylistHandler($this->playlists, $visibility)(new ChangePlaylistCommand($this->playlist->getPublicId(), $actor, $scope, $change));
    }

    /**
     * @param list<string> $names
     *
     * @return list<Uuid>
     */
    private function ids(array $names): array
    {
        return array_map(fn (string $name): Uuid => $this->songs[$name] ??= new Uuid(), $names);
    }

    /** @return list<string> the names of the playlist's songs in its order */
    private function contents(): array
    {
        $names = array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $this->songs));

        return array_map(static fn (Uuid $song): string => $names[$song->toString()], $this->playlist->songIds());
    }
}
