<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * @phpstan-import-type MovieRow from MemberVideoCatalogReadInterface
 * @phpstan-type CollectionSummary array{publicId:string,name:string,revision:int,count:int,posterUrl:?string}
 * @phpstan-type CollectionView array{publicId:string,name:string,revision:int,count:int,posterUrl:?string,movies:list<MovieRow>}
 */
interface PersonalMovieCollectionPortInterface
{
    public function search(Uuid $owner, LibraryReadScope $scope, SearchOptions $options): SearchResult;
    /** @return CollectionView */
    public function show(Uuid $owner, LibraryReadScope $scope, PublicId $id): array;
    /** @return CollectionView */
    public function create(Uuid $owner, LibraryReadScope $scope, string $name): array;
    /** @return CollectionView */
    public function rename(Uuid $owner, LibraryReadScope $scope, PublicId $id, string $name): array;
    public function delete(Uuid $owner, PublicId $id): void;
    /** @return CollectionView */
    public function addMovie(Uuid $owner, LibraryReadScope $scope, PublicId $id, PublicId $movie): array;
    /** @return CollectionView */
    public function removeMovie(Uuid $owner, LibraryReadScope $scope, PublicId $id, PublicId $movie): array;
    /**
     * @param list<PublicId> $movieIds
     * @return CollectionView
     */
    public function reorder(Uuid $owner, LibraryReadScope $scope, PublicId $id, int $revision, array $movieIds): array;
}
