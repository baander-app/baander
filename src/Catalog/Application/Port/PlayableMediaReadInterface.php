<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\PlayableMedia;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Resolves the media a member names for playback to what the scope can see of it, with the
 * title, artist or series and artwork to show for it. Each method answers null for media that
 * does not exist and for media the scope cannot see alike.
 */
interface PlayableMediaReadInterface
{
    /** The video, titled by a movie or episode the scope can see it as, else by its file name. */
    public function video(PublicId $videoId, LibraryReadScope $scope): ?PlayableMedia;

    /**
     * The episode's video: the named one when it is an available file of the episode, else its
     * first available file. Null also when the episode has no available file, or the named
     * video is not one.
     */
    public function episode(PublicId $episodeId, ?PublicId $videoId, LibraryReadScope $scope): ?PlayableMedia;

    public function song(PublicId $songId, LibraryReadScope $scope): ?PlayableMedia;

    /** @return ?list<PlayableMedia> the album's songs by disc and track number */
    public function albumSongs(PublicId $albumId, LibraryReadScope $scope): ?array;

    /**
     * The album's cover image, whoever may see the album: a party shows its items' artwork to
     * members outside the album's library once it has checked their membership.
     */
    public function albumCoverImageId(PublicId $albumId): ?Uuid;
}
