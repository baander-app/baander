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
 * @phpstan-type GenreGroup array{slug:string,name:string,count:int,posterUrl:?string}
 * @phpstan-type FranchiseGroup array{collectionId:int,name:string,count:int,posterUrl:?string}
 */
interface MovieDiscoveryReadInterface
{
    /** @return array{featured:?MovieRow,recentlyAdded:list<MovieRow>,genres:list<GenreGroup>,franchises:list<FranchiseGroup>} */
    public function discovery(LibraryReadScope $scope, ?Uuid $memberId): array;

    public function genres(SearchOptions $options, LibraryReadScope $scope): SearchResult;

    public function franchises(SearchOptions $options, LibraryReadScope $scope): SearchResult;

    /** @return array{franchise:FranchiseGroup,movies:SearchResult}|null */
    public function franchise(int $collectionId, SearchOptions $options, LibraryReadScope $scope, ?Uuid $memberId): ?array;

    /**
     * @param list<PublicId> $ids
     * @return list<MovieRow>
     */
    public function moviesByPublicIds(array $ids, LibraryReadScope $scope, ?Uuid $memberId): array;

    /**
     * @param list<Uuid> $ids
     * @return list<MovieRow> the visible movies among $ids, in the order of $ids
     */
    public function moviesByIds(array $ids, LibraryReadScope $scope, ?Uuid $memberId): array;

    /**
     * @param list<string> $publicIds
     * @return array<string,?string> Posters keyed by public ID, including visible titles without a poster.
     */
    public function visibleMoviePosters(array $publicIds, LibraryReadScope $scope): array;
}
