<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure;

use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Playlist\Application\Command\CreatePlaylistCommand;
use App\Playlist\Application\DTO\CreatedPlaylist;
use App\Playlist\Application\Port\PlaylistCreationPortInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Model\PlaylistSong;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/** Creates the playlist through the same command as the playlist API, under the owner's own library scope. */
#[AsAlias(PlaylistCreationPortInterface::class)]
final readonly class PlaylistCreation implements PlaylistCreationPortInterface
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private LibraryReadScopeProviderInterface $scopes,
    ) {
    }

    public function createWithSongs(Uuid $ownerId, string $name, array $songIds): CreatedPlaylist
    {
        try {
            $envelope = $this->commandBus->dispatch(new CreatePlaylistCommand(
                name: $name,
                userId: $ownerId,
                songIds: $songIds,
                scope: $this->scopes->forUser($ownerId),
            ));
        } catch (HandlerFailedException $failure) {
            throw HandlerFailure::cause($failure);
        }

        $playlist = $envelope->last(HandledStamp::class)?->getResult();
        if (!$playlist instanceof Playlist) {
            throw new \LogicException('Playlist creation did not return a playlist.');
        }

        return new CreatedPlaylist(
            $playlist->getPublicId(),
            array_map(static fn (PlaylistSong $song): Uuid => $song->getSongId(), $playlist->getSongs()) |> array_values(...),
        );
    }
}
