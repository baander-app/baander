<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\SubsonicAlbum;
use App\Catalog\Application\Dto\SubsonicArtist;
use App\Catalog\Application\Dto\SubsonicCollection;
use App\Catalog\Application\Dto\SubsonicSong;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Lists the catalog for the Subsonic-compatible API: whole pages at once, with the counts, credits
 * and genres that the protocol wants on every entry. Only items the scope can read are returned.
 */
interface SubsonicCatalogReadInterface
{
    /**
     * @param list<Uuid> $ids
     *
     * @return list<SubsonicSong> in the order of $ids
     */
    public function songs(array $ids, LibraryReadScope $scope): array;

    /**
     * @param list<Uuid> $ids
     *
     * @return list<SubsonicAlbum> in the order of $ids
     */
    public function albums(array $ids, LibraryReadScope $scope): array;

    /**
     * @param list<Uuid> $ids
     *
     * @return list<SubsonicArtist> in the order of $ids
     */
    public function artists(array $ids, LibraryReadScope $scope): array;

    /** @return list<SubsonicArtist> the artists credited on an album, by name */
    public function albumArtists(LibraryReadScope $scope, int $offset = 0, ?int $limit = null): array;

    /** The artist of that name, in any letter case, whose music the scope can read. */
    public function artistNamed(string $name, LibraryReadScope $scope): ?Uuid;

    /** @return list<Uuid> */
    public function albumIds(SubsonicFilter $filter, SubsonicAlbumOrder $order, LibraryReadScope $scope, int $offset, int $limit): array;

    /** @return list<Uuid> the songs in the order they were added, which stays the same from page to page */
    public function songIds(SubsonicFilter $filter, LibraryReadScope $scope, int $offset, int $limit): array;

    /** @return list<Uuid> up to $limit different songs, drawn anew on each call */
    public function randomSongIds(SubsonicFilter $filter, LibraryReadScope $scope, int $limit): array;

    /**
     * @param list<string> $publicIds as a client sent them, so any text
     *
     * @return list<?Uuid> the internal ID of each, or null in the place of one that names no song the scope can read
     */
    public function songIdsByPublicId(array $publicIds, LibraryReadScope $scope): array;

    /** @return list<Uuid> the songs of the album by disc, track and title */
    public function songIdsOfAlbum(Uuid $album, LibraryReadScope $scope): array;

    /**
     * @param string $artist a primary credit of the song, or an empty string for any artist
     *
     * @return list<Uuid> the songs of that title, both compared without regard to letter case
     */
    public function songIdsNamed(string $title, string $artist, LibraryReadScope $scope): array;

    /** @return list<array{name: string, songCount: int, albumCount: int}> the genres that have a song, by name */
    public function genres(LibraryReadScope $scope): array;

    public function collection(LibraryReadScope $scope): SubsonicCollection;
}
