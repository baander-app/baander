<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\Artist;
use App\Catalog\Domain\ValueObject\MusicbrainzId;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface ArtistPortInterface
{
    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?Artist;

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?Artist;

    /**
     * @param list<Uuid> $uuids
     *
     * @return array<string, Artist> the artists among them the scope can read, keyed by UUID string
     */
    public function findVisibleByUuids(array $uuids, LibraryReadScope $scope): array;

    /**
     * @param list<PublicId> $publicIds
     *
     * @return array<string, Artist> the artists among them the scope can read, keyed by public ID
     */
    public function findVisibleByPublicIds(array $publicIds, LibraryReadScope $scope): array;

    /**
     * Locks the artist's row FOR KEY SHARE until the caller's transaction ends, so a member's love or
     * rating of it can be stored: a merge or deletion of the artist, which locks the row FOR UPDATE, commits
     * before this returns or waits for the caller.
     *
     * @return bool false when the artist no longer exists
     *
     * @throws \LogicException outside a transaction, before locking anything
     */
    public function lockForMark(Uuid $id): bool;

    /**
     * Locks the artist's row FOR NO KEY UPDATE until the caller's transaction ends, against another change, a merge or
     * a deletion of it. What members write about the artist goes on.
     *
     * @return bool false when the artist no longer exists
     *
     * @throws \LogicException outside a transaction, before locking anything
     */
    public function lockForChange(Uuid $id): bool;

    public function searchVisible(SearchOptions $options, LibraryReadScope $scope): SearchResult;

    public function countVisible(LibraryReadScope $scope): int;

    public function findByPublicId(PublicId $publicId): ?Artist;

    public function findByUuid(Uuid $uuid): ?Artist;

    /**
     * Re-reads the artist from the database, replacing any state this process holds for it, so a
     * decision taken after slow work sees edits other processes committed meanwhile.
     */
    public function findFreshByUuid(Uuid $uuid): ?Artist;

    public function findByMbid(?MusicbrainzId $mbid): ?Artist;

    public function findByName(string $name): ?Artist;

    /**
     * @param list<Uuid> $uuids
     *
     * @return array<string, Artist> keyed by UUID string; an artist that does not exist is absent
     */
    public function findByUuids(array $uuids): array;

    /**
     * A keyset page of the artists that hold a MusicBrainz ID and miss, in an unlocked field, one of
     * the details an artist sync fills (Artist::SYNCED_DETAILS), or are a person without a link to
     * the person's record.
     *
     * @return array<string, string> the MusicBrainz ID of each, by artist ID, at most $limit in ascending ID
     *                               order after $after; empty once the walk is complete
     */
    public function identifiedWithMissingDetailsAfter(?Uuid $after, int $limit): array;

    public function search(SearchOptions $options): SearchResult;

    public function count(): int;

    public function save(Artist $artist): void;

    public function persist(Artist $artist): void;

    public function flush(): void;

    public function delete(Artist $artist): void;

    /** @return bool false, changing nothing, when the artist or the song does not exist; true when the credit exists afterwards */
    public function addSongToArtist(Uuid $artistId, Uuid $songId, string $role): bool;

    /** @return bool false, changing nothing, when the artist has no credit on the song */
    public function removeSongFromArtist(Uuid $artistId, Uuid $songId): bool;

    /** @return list<string|null> the roles of the artist's credits on the song, empty when it has none */
    public function songCreditRoles(Uuid $artistId, Uuid $songId): array;

    /**
     * Changes the role of the credit holding $currentRole. When the artist already holds $role on
     * the song, the credit holding $currentRole is removed instead.
     *
     * @param string|null $currentRole the role of the credit to change; null names a credit without a role
     * @return bool false, changing nothing, when the artist has no credit with $currentRole on the song
     */
    public function updateSongRole(Uuid $artistId, Uuid $songId, ?string $currentRole, string $role): bool;

    /** @return bool false, changing nothing, when the artist or the album does not exist; true when the credit exists afterwards */
    public function addAlbumToArtist(Uuid $artistId, Uuid $albumId, string $role): bool;

    /** @return bool false, changing nothing, when the artist has no credit on the album */
    public function removeAlbumFromArtist(Uuid $artistId, Uuid $albumId): bool;

    /** @return list<string|null> the roles of the artist's credits on the album, empty when it has none */
    public function albumCreditRoles(Uuid $artistId, Uuid $albumId): array;

    /**
     * Changes the role of the credit holding $currentRole. When the artist already holds $role on
     * the album, the credit holding $currentRole is removed instead.
     *
     * @param string|null $currentRole the role of the credit to change; null names a credit without a role
     * @return bool false, changing nothing, when the artist has no credit with $currentRole on the album
     */
    public function updateAlbumRole(Uuid $artistId, Uuid $albumId, ?string $currentRole, string $role): bool;
}
