<?php

declare(strict_types=1);

namespace App\Playlist\Application\Port;

use App\Playlist\Application\DTO\MemberPlaylist;
use App\Playlist\Application\DTO\PlaylistChange;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The playlists a member owns or collaborates on, for an adapter of another context that knows the
 * member and their library scope but has no security token to ask a voter about. The rights are
 * those of the playlist API, with two exceptions: an administrator sees no playlist of someone else,
 * and nobody changes the songs of a smart playlist.
 */
interface MemberPlaylistsInterface
{
    public const int DESCRIPTION_LENGTH = 2000;

    /** @return list<MemberPlaylist> by name */
    public function all(Uuid $member, LibraryReadScope $scope): array;

    public function find(PublicId $playlist, Uuid $member, LibraryReadScope $scope): ?MemberPlaylist;

    /** @return list<Uuid> the playlist's songs that the scope can read, in its order */
    public function songsOf(MemberPlaylist $playlist, LibraryReadScope $scope): array;

    /**
     * Applies the whole change or nothing. Songs of the playlist that the scope cannot read stay in it.
     *
     * @throws NotFoundException     when the playlist is not the member's or a place holds no song
     * @throws AccessDeniedException when the member may not make a part of the change
     * @throws ConflictException     when the playlist would hold too many songs, or other changes keep overtaking this one
     */
    public function change(PublicId $playlist, Uuid $member, LibraryReadScope $scope, PlaylistChange $change): void;

    /**
     * @throws NotFoundException     when the playlist is not the member's
     * @throws AccessDeniedException when the member only collaborates on it
     */
    public function delete(PublicId $playlist, Uuid $member): void;
}
