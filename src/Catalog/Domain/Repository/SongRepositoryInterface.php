<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\ValueObject\ArtistRole;
use App\Shared\Domain\Exception\CursorMismatchException;
use App\Shared\Domain\Model\Cursor;
use App\Shared\Domain\Model\CursorPage;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Repository\Searchable;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface SongRepositoryInterface extends Searchable
{
    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?Song;

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?Song;

    /**
     * @param Uuid[] $uuids
     * @return array<string, Song> keyed by UUID string
     */
    public function findVisibleByUuids(array $uuids, LibraryReadScope $scope): array;

    /**
     * @param list<PublicId> $publicIds
     *
     * @return array<string, Song> the songs among them the scope can read, keyed by public ID
     */
    public function findVisibleByPublicIds(array $publicIds, LibraryReadScope $scope): array;

    /**
     * Locks the song's row FOR SHARE until the caller's transaction ends, so a member's love or
     * rating of it can be stored. A merge or deletion that holds the row, also FOR NO KEY UPDATE as an album
     * merge holds the songs it folds, commits before this returns, and one that comes later waits
     * for the caller. FOR KEY SHARE, which the mark's foreign key takes, would pass that merge: the
     * set could then wait on the mark the merge moves while the merge's delete of the song waits
     * on the set.
     *
     * @return bool false when the song no longer exists
     *
     * @throws \LogicException outside a transaction, before locking anything
     */
    public function lockForMark(Uuid $id): bool;

    public function searchVisible(SearchOptions $options, LibraryReadScope $scope): SearchResult;

    public function countVisible(LibraryReadScope $scope): int;

    /**
     * The sort field, when set, must be one of the song list sort fields: title, artist, album, year or added.
     *
     * @throws CursorMismatchException when the cursor was issued for another sort field or order
     */
    public function searchVisibleWithCursor(SearchOptions $options, LibraryReadScope $scope): CursorPage;

    /** @param Uuid[] $songIds
     * @return array<string, string> */
    public function getVisibleArtistNamesForSongs(array $songIds, LibraryReadScope $scope): array;

    /**
     * Titles and stored languages of the albums the scope can read; albums outside it are absent.
     *
     * @param Uuid[] $albumIds
     * @return array<string, array{title: string, language: string|null}> albumUuid => title and stored language
     */
    public function getVisibleAlbumTitlesAndLanguagesByIds(array $albumIds, LibraryReadScope $scope): array;

    public function save(Song $song): void;

    public function persist(Song $song): void;

    public function flush(): void;

    public function findByUuid(Uuid $uuid): ?Song;

    /**
     * Re-reads the song from the database, replacing any state this process holds for it, so a
     * decision taken after slow work sees edits other processes committed meanwhile.
     */
    public function findFreshByUuid(Uuid $uuid): ?Song;

    public function findByPublicId(PublicId $publicId): ?Song;

    /**
     * Locks the rows of these songs, inside the caller's transaction and in ID order, against every
     * other writer of a song until that transaction ends. A play or credit recorded for one of the
     * songs meanwhile does not wait; a love or rating, which locks its song FOR SHARE first, does.
     * Songs that no longer exist are skipped. Read the songs after this call, in statements of
     * their own, to see what a writer that held a lock first committed.
     *
     * @param list<Uuid> $songIds
     */
    public function lockInIdOrder(array $songIds): void;

    /**
     * Locks the rows of these songs FOR UPDATE, inside the caller's transaction and in ID order,
     * before the caller deletes them: a row stored for one of the songs meanwhile, such as a play,
     * waits for the transaction and then fails.
     *
     * @param list<Uuid> $songIds
     */
    public function lockForRemoval(array $songIds): void;

    public function getLibraryIdByPublicId(PublicId $publicId): ?Uuid;

    /**
     * @param list<PublicId> $publicIds
     *
     * @return array<string, Uuid> the library of each song that exists, by the song's public ID
     */
    public function getLibraryIdsByPublicIds(array $publicIds): array;

    /**
     * The songs of the library stored at these paths, whatever the availability of their files.
     * Where several songs share a path, the oldest is returned.
     *
     * @param list<string> $paths
     * @return array<string, Song> keyed by path; a path without a song is absent
     */
    public function findByPathsInLibrary(Uuid $libraryId, array $paths): array;

    public function findByHash(string $hash): ?Song;

    /**
     * @return Song[]
     */
    public function findByAlbum(Uuid $albumId, int $limit = 100): array;

    /**
     * @return Song[]
     */
    public function findByAlbumSortedByTrack(Uuid $albumId): array;

    /**
     * The IDs of every song these albums hold, in one statement and without a limit.
     *
     * @param list<Uuid> $albumIds
     *
     * @return list<Uuid> in ID order
     */
    public function findIdsByAlbums(array $albumIds): array;

    /**
     * Re-reads these songs from the database, replacing any state this process holds for them. A
     * song that no longer exists is absent.
     *
     * @param list<Uuid> $uuids
     *
     * @return array<string, Song> keyed by UUID string, in ID order
     */
    public function findFreshByUuids(array $uuids): array;

    public function searchWithCursor(SearchOptions $options): CursorPage;

    public function count(): int;

    public function countByAlbum(Uuid $albumId): int;

    public function delete(Song $song): void;

    /**
     * Credits the artist on the song under the name the song was tagged with; the next flush writes
     * it. The song may be one persisted in this unit of work and not flushed yet. A song holds at
     * most one credit per artist and role, so the song must not hold this one already.
     *
     * @throws \RuntimeException when the song or the artist does not exist
     */
    public function addArtistCredit(Uuid $songId, Uuid $artistId, string $role, string $creditedName): void;

    /**
     * Deletes every artist credit of the song, of any role, at once rather than on the next flush,
     * so a credit added afterwards may repeat a removed credit's artist and role. A credit added in
     * this unit of work and not flushed yet is not deleted.
     */
    public function removeArtistCredits(Uuid $songId): void;

    /**
     * Replaces the song's primary and featured artist credits with these, writing only what
     * differs: a credit no longer given is deleted and a credit whose credited name changed takes
     * the new name at once, and a missing credit is added on the next flush. Credits of every
     * other role stay.
     *
     * @param list<array{artistId: Uuid, role: ArtistRole, creditedName: string}> $credits the first of each artist and role counts
     *
     * @return bool whether a credit changed
     *
     * @throws \RuntimeException when the song or a credited artist does not exist
     */
    public function replacePerformerCredits(Uuid $songId, array $credits): bool;

    /**
     * Which of these songs have at least one artist credit, of any role. Reads committed credits
     * only, not credits added in this unit of work and not flushed yet.
     *
     * @param list<Uuid> $songIds
     * @return list<string> the UUID of each credited song
     */
    public function findCreditedSongIds(array $songIds): array;

    public function getArtistNameForSong(Uuid $songId): ?string;

    /**
     * @param Uuid[] $songIds
     * @return array<string, string> songUuid => artistName
     */
    public function getArtistNamesForSongs(array $songIds): array;

    /**
     * Get genre names for multiple songs in one query.
     *
     * @param Uuid[] $songIds
     * @return array<string, string[]> songUuid => genreNames
     */
    public function getGenreNamesForSongs(array $songIds): array;

    /**
     * @param Uuid[] $albumIds
     * @return array<string, array{title: string, language: string|null}> albumUuid => title and stored language
     */
    public function getAlbumTitlesAndLanguagesByIds(array $albumIds): array;

    /**
     * @param Uuid[] $uuids
     * @return array<string, Song> keyed by UUID string
     */
    public function findByUuids(array $uuids): array;

    /**
     * Get all songs with their associated data for recommendation generation.
     *
     * @return Song[]
     */
    public function findAllForRecommendations(): array;

    /**
     * Get songs updated after a specific timestamp (for incremental generation).
     *
     * @return Song[]
     */
    public function findUpdatedAfter(\DateTimeImmutable $since): array;
}
