<?php

declare(strict_types=1);

namespace App\Tests\Unit\Playlist\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Model\SongState;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Playlist\Application\Command\AddSongCommand;
use App\Playlist\Application\Command\RemoveSongCommand;
use App\Playlist\Application\Command\ReorderSongsCommand;
use App\Playlist\Application\CommandHandler\AddSongHandler;
use App\Playlist\Application\Port\PlaylistCollaboratorResolverInterface;
use App\Playlist\Application\Port\PlaylistPortInterface;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\ReadModel\PlaylistReadView;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Playlist\Interface\Controller\PlaylistController;
use App\Playlist\Interface\Request\AddSongRequest;
use App\Playlist\Interface\Request\ReorderSongsRequest;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PlaylistSongIdentityTest extends TestCase
{
    /** @return iterable<string, array{'add'|'remove'|'reorder'}> */
    public static function mutations(): iterable
    {
        yield 'add' => ['add'];
        yield 'remove' => ['remove'];
        yield 'reorder' => ['reorder'];
    }

    #[DataProvider('mutations')]
    public function testInternalUuidIsRejectedBeforeSongLookup(string $mutation): void
    {
        $playlist = Playlist::create('Mix', new Uuid());
        $lookup = $this->createMock(PlaylistSongVisibilityInterface::class);
        $lookup->expects(self::never())->method('findVisibleSongId');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = $this->controller($playlist, $lookup, $bus);

        self::assertSame(400, $this->mutate($controller, $playlist, $mutation, (new Uuid())->toString())->getStatusCode());
    }

    #[DataProvider('mutations')]
    public function testUnavailableSongPublicIdDoesNotMutatePlaylist(string $mutation): void
    {
        $playlist = Playlist::create('Mix', new Uuid());
        $lookup = $this->createMock(PlaylistSongVisibilityInterface::class);
        $lookup->expects(self::once())->method('findVisibleSongId')
            ->with(self::isInstanceOf(PublicId::class), LibraryReadScope::none())->willReturn(null);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = $this->controller($playlist, $lookup, $bus);

        self::assertSame(404, $this->mutate($controller, $playlist, $mutation, (new PublicId())->toString())->getStatusCode());
    }

    public function testAddResolvesPublicIdAndAnswersWithPublicId(): void
    {
        $playlist = Playlist::create('Mix', new Uuid());
        $songId = new Uuid();
        $songPublicId = new PublicId();
        $lookup = $this->createMock(PlaylistSongVisibilityInterface::class);
        $lookup->expects(self::once())->method('findVisibleSongId')->with($songPublicId, LibraryReadScope::none())->willReturn($songId);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(self::callback(static fn (AddSongCommand $command): bool => $command->getSongId()->equals($songId)
                && $command->getActorUuid()->equals($playlist->getUserId())))
            ->willReturnCallback(static function (AddSongCommand $message) use ($playlist, $songId): Envelope {
                $playlist->appendSong($songId);
                return new Envelope($message, [new HandledStamp($playlist, 'add')]);
            });
        $response = $this->mutate($this->controller($playlist, $lookup, $bus), $playlist, 'add', $songPublicId->toString());

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['songId' => $songPublicId->toString(), 'position' => 0], json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testAppendUsesTheHandlersCurrentMembershipAndReportsItsPosition(): void
    {
        $initial = Playlist::create('Mix', new Uuid());
        $first = new Uuid();
        $initial->addSong($first, 0);
        $current = clone $initial;
        $current->addSong(new Uuid(), 1);
        $requested = new Uuid();
        $lookup = $this->createStub(PlaylistSongVisibilityInterface::class);
        $lookup->method('findVisibleSongId')->willReturn($requested);
        $lookup->method('isVisible')->willReturn(true);
        $repository = $this->createMock(PlaylistRepositoryInterface::class);
        $repository->method('findByUuid')->willReturn($current);
        $repository->expects(self::once())->method('save')->with(self::callback(
            static fn (Playlist $playlist): bool => array_map(static fn ($song): int => $song->getPosition(), $playlist->getSongs()) === [0, 1, 2],
        ));
        $handler = new AddSongHandler($repository, $lookup);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static fn (AddSongCommand $command): Envelope => new Envelope($command, [new HandledStamp($handler($command), 'add')]),
        );

        $response = $this->mutate($this->controller($initial, $lookup, $bus), $initial, 'add', (new PublicId())->toString());

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(2, json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['position']);
    }

    public function testDuplicateAppendReportsItsExistingPositionWithoutSaving(): void
    {
        $initial = Playlist::create('Mix', new Uuid());
        $current = clone $initial;
        $requested = new Uuid();
        $current->addSong($requested, 7);
        $lookup = $this->createStub(PlaylistSongVisibilityInterface::class);
        $lookup->method('findVisibleSongId')->willReturn($requested);
        $lookup->method('isVisible')->willReturn(true);
        $repository = $this->createMock(PlaylistRepositoryInterface::class);
        $repository->method('findByUuid')->willReturn($current);
        $repository->expects(self::never())->method('save');
        $handler = new AddSongHandler($repository, $lookup);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static fn (AddSongCommand $command): Envelope => new Envelope($command, [new HandledStamp($handler($command), 'add')]),
        );

        $response = $this->mutate($this->controller($initial, $lookup, $bus), $initial, 'add', (new PublicId())->toString());

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(7, json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['position']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAppendResults(): iterable
    {
        yield 'missing result' => ['missing'];
        yield 'wrong result type' => ['wrong_type'];
        yield 'missing membership' => ['missing_membership'];
    }

    #[DataProvider('invalidAppendResults')]
    public function testAppendRequiresTheHandledMembership(string $kind): void
    {
        $playlist = Playlist::create('Mix', new Uuid());
        $lookup = $this->createStub(PlaylistSongVisibilityInterface::class);
        $lookup->method('findVisibleSongId')->willReturn(new Uuid());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static fn (AddSongCommand $command): Envelope => match ($kind) {
                'missing' => new Envelope($command),
                'wrong_type' => new Envelope($command, [new HandledStamp('invalid', 'add')]),
                default => new Envelope($command, [new HandledStamp($playlist, 'add')]),
            },
        );
        $this->expectException(\LogicException::class);

        $this->mutate($this->controller($playlist, $lookup, $bus), $playlist, 'add', (new PublicId())->toString());
    }

    public function testRemoveResolvesPublicIdToInternalCommandIdentity(): void
    {
        $playlist = Playlist::create('Mix', new Uuid());
        $songId = new Uuid();
        $songPublicId = new PublicId();
        $lookup = $this->createMock(PlaylistSongVisibilityInterface::class);
        $lookup->expects(self::once())->method('findVisibleSongId')->with($songPublicId, LibraryReadScope::none())->willReturn($songId);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(self::callback(static fn (RemoveSongCommand $command): bool => $command->getSongId()->equals($songId)))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        self::assertSame(204, $this->mutate($this->controller($playlist, $lookup, $bus), $playlist, 'remove', $songPublicId->toString())->getStatusCode());
    }

    public function testReorderResolvesPublicIdsAndReturnsTheHandledRevision(): void
    {
        $owner = new Uuid();
        $playlist = Playlist::create('Mix', $owner);
        $songId = new Uuid();
        $lookup = $this->createMock(PlaylistSongVisibilityInterface::class);
        $lookup->expects(self::once())->method('findVisibleSongId')->willReturn($songId);
        $bus = $this->createMock(MessageBusInterface::class);
        $revision = str_repeat('a', 16);
        $bus->expects(self::once())->method('dispatch')->with(self::callback(
            static fn (ReorderSongsCommand $command): bool => $command->actorUuid->equals($owner)
                && $command->playlistId->equals($playlist->getId())
                && $command->songIds[0]->equals($songId)
                && $command->expectedRevision === $playlist->getRevision(),
        ))->willReturnCallback(static fn (object $command): Envelope => new Envelope($command, [new HandledStamp($revision, 'reorder')]));

        $response = $this->mutate($this->controller($playlist, $lookup, $bus), $playlist, 'reorder', (new PublicId())->toString());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($revision, json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data']['revision']);
    }

    public function testDetailRevisionDescribesTheAggregateUsedForSongs(): void
    {
        $playlist = Playlist::create('Loaded order', new Uuid());
        $playlist->addSong(new Uuid(), 0);
        $playlist->markPersisted(7);
        $revision = $playlist->getRevision();
        $view = new PlaylistReadView(
            $playlist->getId(), $playlist->getPublicId(), new PublicId(), [], 'Later read', null,
            false, false, false, [], $playlist->getCreatedAt(), $playlist->getUpdatedAt(), 99, [],
        );
        $playlists = $this->createMock(PlaylistPortInterface::class);
        $playlists->expects(self::once())->method('findByPublicId')->willReturn($playlist);
        $playlists->expects(self::once())->method('findRead')->willReturn($view);
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('findVisibleByUuids')->willReturn([]);
        $songs->method('getVisibleArtistNamesForSongs')->willReturn([]);
        $songs->method('getVisibleAlbumTitlesAndLanguagesByIds')->willReturn([]);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn(LibraryReadScope::none());
        $controller = new PlaylistController($security, $playlists, $songs, $this->createStub(MessageBusInterface::class), $scopes, $this->createStub(PlaylistCollaboratorResolverInterface::class), $this->createStub(PlaylistSongVisibilityInterface::class), $this->createStub(SongAvailabilityPortInterface::class), new PublicOrigins('https://baander.app'));

        $response = $controller->show($playlist->getPublicId()->toString(), new Request());
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        self::assertSame($revision, $data['revision']);
        self::assertSame([], $data['songs']);
        self::assertSame(0, $data['songCount']);
    }

    public function testDetailKeepsUnavailableSongsInOrderAndProjectsOnlyVisibleSongs(): void
    {
        $albumId = new Uuid();
        $albumPublicId = new PublicId();
        $visible = [];
        foreach (['Available', 'Unavailable'] as $title) {
            $song = Song::create($albumId, $title, '/music/' . $title . '.flac', 1, 'audio/flac');
            $visible[] = Song::reconstitute(new SongState(...array_replace(
                get_object_vars($song->getState()), ['albumPublicId' => $albumPublicId],
            )));
        }
        $playlist = Playlist::create('Mixed availability', new Uuid());
        $playlist->addSong($visible[0]->getId(), 0);
        $playlist->addSong(new Uuid(), 1);
        $playlist->addSong($visible[1]->getId(), 2);
        $view = new PlaylistReadView(
            $playlist->getId(), $playlist->getPublicId(), new PublicId(), [], 'Mixed availability', null,
            false, false, false, [], $playlist->getCreatedAt(), $playlist->getUpdatedAt(), 3, [],
        );
        $playlists = $this->createStub(PlaylistPortInterface::class);
        $playlists->method('findByPublicId')->willReturn($playlist);
        $playlists->method('findRead')->willReturn($view);
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $songs = $this->createStub(SongPortInterface::class);
        $songs->method('findVisibleByUuids')->willReturn([
            $visible[0]->getId()->toString() => $visible[0],
            $visible[1]->getId()->toString() => $visible[1],
        ]);
        $availability = $this->createMock(SongAvailabilityPortInterface::class);
        $availability->expects(self::once())->method('forSongs')->with($visible)->willReturn([
            $visible[0]->getId()->toString() => true,
            $visible[1]->getId()->toString() => false,
        ]);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn(LibraryReadScope::unrestricted());
        $controller = new PlaylistController($security, $playlists, $songs, $this->createStub(MessageBusInterface::class), $scopes, $this->createStub(PlaylistCollaboratorResolverInterface::class), $this->createStub(PlaylistSongVisibilityInterface::class), $availability, new PublicOrigins('https://baander.app'));

        $response = $controller->show($playlist->getPublicId()->toString(), new Request());

        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame([true, false], array_column($data['songs'], 'available'));
        self::assertSame([0, 2], array_column($data['songs'], 'position'));
        self::assertSame(2, $data['songCount']);
        foreach ($data['songs'] as $song) {
            self::assertArrayNotHasKey('path', $song);
        }
    }

    private function controller(Playlist $playlist, PlaylistSongVisibilityInterface $lookup, MessageBusInterface $bus): PlaylistController
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $identity = $this->createStubForIntersectionOfInterfaces([AuthenticatedUserIdentityInterface::class, UserInterface::class]);
        $identity->method('getId')->willReturn($playlist->getUserId()->toString());
        $security->method('getUser')->willReturn($identity);
        $playlists = $this->createMock(PlaylistPortInterface::class);
        $playlists->method('findByPublicId')->willReturn($playlist);
        $playlists->expects(self::never())->method('save');
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn(LibraryReadScope::none());
        $controller = new PlaylistController($security, $playlists, $this->createStub(SongPortInterface::class), $bus, $scopes, $this->createStub(PlaylistCollaboratorResolverInterface::class), $lookup, $this->createStub(SongAvailabilityPortInterface::class), new PublicOrigins('https://baander.app'));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $controller->setTranslator($translator);

        return $controller;
    }

    private function mutate(PlaylistController $controller, Playlist $playlist, string $mutation, string $songId): JsonResponse
    {
        return match ($mutation) {
            'add' => $controller->addSong($playlist->getPublicId()->toString(), new AddSongRequest($songId)),
            'remove' => $controller->removeSong($playlist->getPublicId()->toString(), $songId),
            'reorder' => $controller->reorder($playlist->getPublicId()->toString(), new ReorderSongsRequest([$songId], $playlist->getRevision())),
            default => throw new \LogicException('Unknown playlist mutation fixture.'),
        };
    }
}
