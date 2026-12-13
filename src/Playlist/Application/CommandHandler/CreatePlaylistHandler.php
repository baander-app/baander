<?php

declare(strict_types=1);

namespace App\Playlist\Application\CommandHandler;

use App\Playlist\Application\Command\CreatePlaylistCommand;
use App\Playlist\Application\Exception\PlaylistLimitReachedException;
use App\Playlist\Application\PlaylistLimits;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Playlist\Domain\Event\PlaylistCreated;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class CreatePlaylistHandler
{
    public function __construct(
        private readonly PlaylistRepositoryInterface $playlistRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly TransactionPortInterface $transaction,
        private readonly PlaylistSongVisibilityInterface $songVisibility,
    ) {
    }

    /**
     * @throws PlaylistLimitReachedException when the owner already keeps the most playlists allowed,
     *                                       or the songs the owner sees exceed a playlist's limit
     */
    #[AsMessageHandler]
    public function __invoke(CreatePlaylistCommand $command): Playlist
    {
        $playlist = Playlist::create(
            $command->getName(),
            $command->getUserId(),
            $command->getDescription(),
            $command->isPublic(),
            $command->isCollaborative(),
            $command->isSmart(),
            $command->getSmartRules(),
        );
        $this->addVisibleSongs($playlist, $command);

        // The owner's lock makes concurrent creates count in turn, so none passes the cap.
        $this->transaction->run(function () use ($playlist): void {
            $this->playlistRepository->lockOwnerPlaylists($playlist->getUserId());
            if ($this->playlistRepository->countOwnedBy($playlist->getUserId()) >= PlaylistLimits::PLAYLISTS_PER_OWNER) {
                throw PlaylistLimitReachedException::playlists();
            }

            $this->playlistRepository->save($playlist);
        });

        $this->eventDispatcher->dispatch(new PlaylistCreated(
            playlistId: $playlist->getId(),
            name: $playlist->getName(),
            isPublic: $command->isPublic(),
            userId: $command->getUserId(),
        ));

        return $playlist;
    }

    /** Appends the command's songs the owner sees, each once, in the command's order. */
    private function addVisibleSongs(Playlist $playlist, CreatePlaylistCommand $command): void
    {
        $scope = $command->getScope();
        if ($scope === null) {
            return;
        }

        $songs = $this->songVisibility->visibleSongs($command->getSongIds(), $scope);
        if (count($songs) > PlaylistLimits::SONGS_PER_PLAYLIST) {
            throw PlaylistLimitReachedException::songs();
        }
        foreach ($songs as $position => $songId) {
            $playlist->addSong($songId, $position);
        }
    }
}
