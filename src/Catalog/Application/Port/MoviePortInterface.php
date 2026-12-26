<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\Movie;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface MoviePortInterface
{
    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?Movie;

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?Movie;

    public function searchVisible(SearchOptions $options, LibraryReadScope $scope): SearchResult;

    public function countVisible(LibraryReadScope $scope): int;

    /** @return list<Uuid> At most 100 IDs in ascending order */
    public function movieIdsByLibraryAfter(Uuid $libraryId, ?Uuid $after = null, int $limit = 100): array;

    public function findByPublicId(PublicId $publicId): ?Movie;

    public function findByUuid(Uuid $uuid): ?Movie;

    /**
     * Locks the movie's row FOR KEY SHARE until the caller's transaction ends, so a member's love of
     * it can be stored: a deletion of the movie waits for the transaction, and one that holds the
     * row first commits before this returns.
     *
     * @return bool false when the movie no longer exists
     *
     * @throws \LogicException outside a transaction, before locking anything
     */
    public function lockForMark(Uuid $id): bool;

    /**
     * @return Movie[]
     */
    public function findByLibrary(Uuid $libraryId): array;

    public function findByTitleAndLibrary(string $title, Uuid $libraryId): ?Movie;

    public function findByTmdbId(?int $tmdbId): ?Movie;

    public function search(SearchOptions $options): SearchResult;

    public function count(): int;

    public function save(Movie $movie): void;

    /** Updates an existing movie's provider metadata while preserving its other state. */
    public function saveMetadata(Movie $movie): void;

    public function persist(Movie $movie): void;

    public function flush(): void;

    public function delete(Movie $movie): void;
}
