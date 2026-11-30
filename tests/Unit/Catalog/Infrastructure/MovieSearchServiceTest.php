<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\MoviePeopleReadInterface;
use App\Catalog\Application\Port\PersonalMovieCollectionPortInterface;
use App\Catalog\Infrastructure\MovieSearchService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

final class MovieSearchServiceTest extends TestCase
{
    public function testEmptyQueryReturnsEmptyGroupsWithoutReadingTheLibrary(): void
    {
        $movies = $this->createMock(MemberVideoCatalogReadInterface::class);
        $movies->expects(self::never())->method('movies');
        $people = $this->createMock(MoviePeopleReadInterface::class);
        $people->expects(self::never())->method('searchMovies');
        $discovery = $this->createMock(MovieDiscoveryReadInterface::class);
        $discovery->expects(self::never())->method('franchises');
        $collections = $this->createMock(PersonalMovieCollectionPortInterface::class);
        $collections->expects(self::never())->method('search');
        $service = new MovieSearchService($movies, $people, $discovery, $collections);

        self::assertSame([
            'movies' => [],
            'people' => [],
            'franchises' => [],
            'collections' => [],
        ], $service->search(Uuid::v7(), LibraryReadScope::unrestricted(), '  '));
    }

    public function testSearchGroupsCarryTheCurrentMemberAndCapEachRead(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $options = SearchOptions::create('Friday', 8);
        $person = ['publicId' => (string) new PublicId(), 'name' => 'Friday Person'];
        $franchise = ['collectionId' => 12, 'name' => 'Friday Films', 'count' => 1, 'posterUrl' => null];
        $collection = [
            'publicId' => (string) new PublicId(),
            'name' => 'Friday Picks',
            'revision' => 3,
            'count' => 0,
            'posterUrl' => null,
        ];
        $movies = $this->createMock(MemberVideoCatalogReadInterface::class);
        $movies->expects(self::once())->method('movies')->with(self::equalTo($options), $scope, $member)->willReturn(SearchResult::empty());
        $people = $this->createMock(MoviePeopleReadInterface::class);
        $people->expects(self::once())->method('searchMovies')->with(self::equalTo($options), $scope)->willReturn(SearchResult::create([$person], 1));
        $discovery = $this->createMock(MovieDiscoveryReadInterface::class);
        $discovery->expects(self::once())->method('franchises')->with(self::equalTo($options), $scope)->willReturn(SearchResult::create([$franchise], 1));
        $collections = $this->createMock(PersonalMovieCollectionPortInterface::class);
        $collections->expects(self::once())->method('search')->with($member, $scope, self::equalTo($options))->willReturn(SearchResult::create([$collection], 1));
        $service = new MovieSearchService($movies, $people, $discovery, $collections);

        $result = $service->search($member, $scope, ' Friday ');

        self::assertSame([], $result['movies']);
        self::assertSame([$person], $result['people']);
        self::assertSame([$franchise], $result['franchises']);
        self::assertSame([$collection], $result['collections']);
    }
}
