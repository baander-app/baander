<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\MoviePeopleReadInterface;
use App\Catalog\Application\Port\MovieSearchReadInterface;
use App\Catalog\Application\Port\PersonalMovieCollectionPortInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * @phpstan-import-type MovieRow from MemberVideoCatalogReadInterface
 * @phpstan-import-type FranchiseGroup from MovieDiscoveryReadInterface
 * @phpstan-import-type CollectionSummary from PersonalMovieCollectionPortInterface
 * @phpstan-import-type MovieSearchGroups from MovieSearchReadInterface
 */
final readonly class MovieSearchService implements MovieSearchReadInterface
{
    private const int GROUP_LIMIT = 8;

    public function __construct(
        private MemberVideoCatalogReadInterface $movies,
        private MoviePeopleReadInterface $people,
        private MovieDiscoveryReadInterface $discovery,
        private PersonalMovieCollectionPortInterface $collections,
    ) {}

    public function search(Uuid $member, LibraryReadScope $scope, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['movies' => [], 'people' => [], 'franchises' => [], 'collections' => []];
        }
        $options = SearchOptions::create($query, self::GROUP_LIMIT);
        /** @var list<MovieRow> $movies */
        $movies = $this->movies->movies($options, $scope, $member)->getItems();
        /** @var list<array<string,mixed>> $people */
        $people = $this->people->searchMovies($options, $scope)->getItems();
        /** @var list<FranchiseGroup> $franchises */
        $franchises = $this->discovery->franchises($options, $scope)->getItems();
        /** @var list<CollectionSummary> $collections */
        $collections = $this->collections->search($member, $scope, $options)->getItems();

        return [
            'movies' => $movies,
            'people' => $people,
            'franchises' => $franchises,
            'collections' => $collections,
        ];
    }

}
