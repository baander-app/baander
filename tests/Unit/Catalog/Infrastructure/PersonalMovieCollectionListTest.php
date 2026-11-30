<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Catalog\Domain\Repository\PersonalMovieCollectionRepositoryInterface;
use App\Catalog\Infrastructure\PersonalMovieCollectionService;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

final class PersonalMovieCollectionListTest extends TestCase
{
    public function testListProjectsSharedMoviesOnceAndPreservesCollectionOrder(): void
    {
        $owner = Uuid::v7();
        $first = new PublicId();
        $second = new PublicId();
        $hidden = new PublicId();
        $forward = PersonalMovieCollection::create($owner, 'Forward');
        $reverse = PersonalMovieCollection::create($owner, 'Reverse');
        foreach ([$first, $hidden, $second] as $id) {
            $forward->add($id);
        }
        foreach ([$second, $first] as $id) {
            $reverse->add($id);
        }
        $empty = PersonalMovieCollection::create($owner, 'Empty');
        $repository = $this->createStub(PersonalMovieCollectionRepositoryInterface::class);
        $repository->method('searchOwned')->willReturn(SearchResult::create([$forward, $reverse, $empty], 3));
        $scope = LibraryReadScope::none();
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::once())->method('visibleMoviePosters')->with([
            $first->toString(), $hidden->toString(), $second->toString(),
        ], $scope)->willReturn([$first->toString() => null, $second->toString() => 'https://media.baander.app/second.jpg']);
        $transaction = $this->createStub(TransactionPortInterface::class);
        $service = new PersonalMovieCollectionService($repository, $movies, $transaction);

        $result = $service->search($owner, $scope, SearchOptions::create(''));
        $views = $result->getItems();

        self::assertSame(3, $result->getTotal());
        self::assertSame([2, 2, 0], array_column($views, 'count'));
        self::assertSame([null, 'https://media.baander.app/second.jpg', null], array_column($views, 'posterUrl'));
        self::assertArrayNotHasKey('movies', $views[0]);
    }
}
