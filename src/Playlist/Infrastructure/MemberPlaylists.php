<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure;

use App\Playlist\Application\Command\ChangePlaylistCommand;
use App\Playlist\Application\Command\DeletePlaylistCommand;
use App\Playlist\Application\DTO\MemberPlaylist;
use App\Playlist\Application\DTO\PlaylistChange;
use App\Playlist\Application\Port\MemberPlaylistsInterface;
use App\Playlist\Infrastructure\Doctrine\Query\MemberPlaylistsReadQuery;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsAlias(MemberPlaylistsInterface::class)]
final readonly class MemberPlaylists implements MemberPlaylistsInterface
{
    public function __construct(
        private MemberPlaylistsReadQuery $playlists,
        private MessageBusInterface $commandBus,
    ) {
    }

    #[\Override]
    public function all(Uuid $member, LibraryReadScope $scope): array
    {
        return $this->playlists->all($member, $scope);
    }

    #[\Override]
    public function find(PublicId $playlist, Uuid $member, LibraryReadScope $scope): ?MemberPlaylist
    {
        return $this->playlists->find($playlist, $member, $scope);
    }

    #[\Override]
    public function songsOf(MemberPlaylist $playlist, LibraryReadScope $scope): array
    {
        return $this->playlists->songsOf($playlist->id, $scope);
    }

    #[\Override]
    public function change(PublicId $playlist, Uuid $member, LibraryReadScope $scope, PlaylistChange $change): void
    {
        $this->run(new ChangePlaylistCommand($playlist, $member, $scope, $change));
    }

    #[\Override]
    public function delete(PublicId $playlist, Uuid $member): void
    {
        $this->run(new DeletePlaylistCommand($playlist, $member));
    }

    private function run(ChangePlaylistCommand|DeletePlaylistCommand $command): void
    {
        try {
            $this->commandBus->dispatch($command);
        } catch (HandlerFailedException $failure) {
            throw HandlerFailure::cause($failure);
        }
    }
}
