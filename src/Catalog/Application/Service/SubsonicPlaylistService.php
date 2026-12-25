<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Playlist\Application\DTO\MemberPlaylist;
use App\Playlist\Application\DTO\PlaylistChange;
use App\Playlist\Application\Port\MemberPlaylistsInterface;
use App\Playlist\Application\Port\PlaylistCreationPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The member's playlists behind the Subsonic-compatible API. Songs come as the client sent them: an
 * ID of no song the member can see is left out, and only a list without any other song is refused.
 */
final readonly class SubsonicPlaylistService
{
    public function __construct(
        private MemberPlaylistsInterface $playlists,
        private PlaylistCreationPortInterface $creation,
        private SubsonicCatalogReadInterface $catalog,
        private SubsonicEntryWriter $entries,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(SubsonicMember $member): array
    {
        return array_map(
            static fn (MemberPlaylist $playlist): array => SubsonicEntryMapper::playlist($playlist, $member),
            $this->playlists->all($member->id, $member->scope),
        );
    }

    /** @return array<string, mixed>|null */
    public function playlist(PublicId $publicId, SubsonicMember $member): ?array
    {
        $playlist = $this->playlists->find($publicId, $member->id, $member->scope);

        return $playlist === null ? null : [
            ...SubsonicEntryMapper::playlist($playlist, $member),
            'entry' => $this->entries->songs($this->playlists->songsOf($playlist, $member->scope), $member),
        ];
    }

    /**
     * @param list<string> $songs
     *
     * @throws InvalidInputException when the name is blank or too long
     * @throws NotFoundException     when none of the given songs can be used
     * @throws ConflictException     when a limit is reached
     */
    public function create(string $name, array $songs, SubsonicMember $member): PublicId
    {
        self::assertName($name);

        return $this->creation->createWithSongs($member->id, $name, $this->usable($songs, $member))->publicId;
    }

    /**
     * Makes the songs the playlist's only ones, apart from those in it that the member cannot see.
     *
     * @param list<string> $songs
     *
     * @throws NotFoundException     when the playlist is not the member's or none of the given songs can be used
     * @throws AccessDeniedException when the member may not change its songs
     * @throws ConflictException     when a limit is reached or other changes keep overtaking this one
     */
    public function replaceSongs(PublicId $playlist, array $songs, SubsonicMember $member): void
    {
        $this->playlists->change($playlist, $member->id, $member->scope, new PlaylistChange(songs: $this->usable($songs, $member)));
    }

    /**
     * @param list<int>    $removedPlaces counted from zero in the songs that the member can see
     * @param list<string> $addedSongs
     *
     * @throws InvalidInputException when the name is blank, or the name or comment too long
     * @throws NotFoundException     when the playlist is not the member's, a place holds no song or none of the given songs can be used
     * @throws AccessDeniedException when the member may not make a part of the change
     * @throws ConflictException     when a limit is reached or other changes keep overtaking this one
     */
    public function change(
        PublicId $playlist,
        ?string $name,
        ?string $comment,
        ?bool $isPublic,
        array $removedPlaces,
        array $addedSongs,
        SubsonicMember $member,
    ): void {
        if ($name !== null) {
            self::assertName($name);
        }
        if (mb_strlen($comment ?? '') > MemberPlaylistsInterface::DESCRIPTION_LENGTH) {
            throw new InvalidInputException(sprintf('A comment has at most %d characters.', MemberPlaylistsInterface::DESCRIPTION_LENGTH));
        }

        $this->playlists->change($playlist, $member->id, $member->scope, new PlaylistChange(
            name: $name,
            description: $comment,
            isPublic: $isPublic,
            removedPlaces: $removedPlaces,
            addedSongs: $this->usable($addedSongs, $member),
        ));
    }

    /**
     * @throws NotFoundException     when the playlist is not the member's
     * @throws AccessDeniedException when the member only collaborates on it
     */
    public function delete(PublicId $playlist, SubsonicMember $member): void
    {
        $this->playlists->delete($playlist, $member->id);
    }

    private static function assertName(string $name): void
    {
        if (trim($name) === '' || mb_strlen($name) > PlaylistCreationPortInterface::NAME_LENGTH) {
            throw new InvalidInputException(sprintf('A playlist needs a name of at most %d characters.', PlaylistCreationPortInterface::NAME_LENGTH));
        }
    }

    /**
     * @param list<string> $songs
     *
     * @return list<Uuid>
     */
    private function usable(array $songs, SubsonicMember $member): array
    {
        $usable = $this->catalog->songIdsByPublicId($songs, $member->scope) |> array_filter(...) |> array_values(...);
        if ($songs !== [] && $usable === []) {
            throw new NotFoundException('None of the songs was found.');
        }

        return $usable;
    }
}
