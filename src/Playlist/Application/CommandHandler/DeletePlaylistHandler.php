<?php

declare(strict_types=1);

namespace App\Playlist\Application\CommandHandler;

use App\Playlist\Application\Command\DeletePlaylistCommand;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class DeletePlaylistHandler
{
    public function __construct(private PlaylistRepositoryInterface $playlists)
    {
    }

    /**
     * @throws NotFoundException     when the actor neither owns the playlist nor collaborates on it
     * @throws AccessDeniedException when the actor only collaborates on it
     */
    #[AsMessageHandler]
    public function __invoke(DeletePlaylistCommand $command): void
    {
        $playlist = $this->playlists->findByPublicId($command->playlistId);
        if ($playlist?->belongsTo($command->actorUuid) !== true) {
            throw new NotFoundException('Playlist not found.');
        }
        if (!$playlist->getUserId()->equals($command->actorUuid)) {
            throw new AccessDeniedException('Only the owner may delete this playlist.');
        }

        $this->playlists->delete($playlist);
    }
}
