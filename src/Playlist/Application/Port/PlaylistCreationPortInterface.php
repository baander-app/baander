<?php

declare(strict_types=1);

namespace App\Playlist\Application\Port;

use App\Playlist\Application\DTO\CreatedPlaylist;
use App\Shared\Domain\Model\Uuid;

/**
 * Creates a playlist for a use case of another context, such as saving a party's recap. The
 * playlist takes only the songs its owner can see through their own library membership.
 */
interface PlaylistCreationPortInterface
{
    /** The longest name a playlist takes, the limit of the playlist API's requests too. */
    public const int NAME_LENGTH = 255;

    /**
     * Creates a private playlist the owner owns, holding each of the songs the owner can see
     * once, in the order given; songs that do not exist or that the owner cannot see stay out.
     * An owner who keeps the most playlists allowed, or songs past a playlist's limit, get the
     * same conflict as from the playlist API, with reason `playlist_limit` or `song_limit`.
     *
     * @param list<Uuid> $songIds
     */
    public function createWithSongs(Uuid $ownerId, string $name, array $songIds): CreatedPlaylist;
}
