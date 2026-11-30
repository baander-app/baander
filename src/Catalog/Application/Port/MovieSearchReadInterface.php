<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * @phpstan-import-type MovieRow from MemberVideoCatalogReadInterface
 * @phpstan-import-type FranchiseGroup from MovieDiscoveryReadInterface
 * @phpstan-import-type CollectionSummary from PersonalMovieCollectionPortInterface
 * @phpstan-type MovieSearchGroups array{movies:list<MovieRow>,people:list<array<string,mixed>>,franchises:list<FranchiseGroup>,collections:list<CollectionSummary>}
 */
interface MovieSearchReadInterface
{
    /** @return MovieSearchGroups */
    public function search(Uuid $member, LibraryReadScope $scope, string $query): array;
}
