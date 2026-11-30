<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Catalog\Domain\Repository\PersonalMovieCollectionRepositoryInterface;
use App\Catalog\Infrastructure\PersonalMovieCollectionService;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

final class PersonalMovieCollectionServiceTest extends TestCase
{
    public function testAStaleReorderDoesNotSave(): void
    {
        $owner = Uuid::v7();
        $collection = PersonalMovieCollection::create($owner, 'Friday Picks');
        $repository = $this->createMock(PersonalMovieCollectionRepositoryInterface::class);
        $repository->expects(self::once())->method('findOwned')->with($owner, $collection->publicId(), true)->willReturn($collection);
        $repository->expects(self::never())->method('save');
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::never())->method('moviesByPublicIds');
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());

        $this->expectException(ConflictException::class);
        $service->reorder($owner, LibraryReadScope::none(), $collection->publicId(), 99, []);
    }

    public function testReorderConflictsWhenARequestedMovieIsNoLongerVisible(): void
    {
        $owner = Uuid::v7();
        $collection = PersonalMovieCollection::create($owner, 'Friday Picks');
        $movie = new PublicId();
        $collection->add($movie);
        $repository = $this->createMock(PersonalMovieCollectionRepositoryInterface::class);
        $repository->method('findOwned')->willReturn($collection);
        $repository->expects(self::never())->method('save');
        $movies = $this->createStub(MovieDiscoveryReadInterface::class);
        $movies->method('moviesByPublicIds')->willReturn([]);
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());

        $this->expectException(ConflictException::class);
        $service->reorder($owner, LibraryReadScope::none(), $collection->publicId(), $collection->revision(), [$movie]);
    }

    public function testAnotherMembersCollectionIsNotDisclosed(): void
    {
        $owner = Uuid::v7();
        $id = new PublicId();
        $repository = $this->createMock(PersonalMovieCollectionRepositoryInterface::class);
        $repository->expects(self::once())->method('findOwned')->with($owner, $id, false)->willReturn(null);
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::never())->method('moviesByPublicIds');
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());

        $this->expectException(NotFoundException::class);
        $service->show($owner, LibraryReadScope::none(), $id);
    }

    public function testAnUnavailableMovieCannotBeAdded(): void
    {
        $owner = Uuid::v7();
        $collection = PersonalMovieCollection::create($owner, 'Friday Picks');
        $movie = new PublicId();
        $repository = $this->createMock(PersonalMovieCollectionRepositoryInterface::class);
        $repository->method('findOwned')->willReturn($collection);
        $repository->expects(self::never())->method('save');
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::once())->method('moviesByPublicIds')->willReturn([]);
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());

        $this->expectException(NotFoundException::class);
        $service->addMovie($owner, LibraryReadScope::none(), $collection->publicId(), $movie);
    }

    public function testReorderKeepsHiddenMembershipAndProjectsOnlyVisibleTitles(): void
    {
        $owner = Uuid::v7();
        $collection = PersonalMovieCollection::create($owner, 'Friday Picks');
        $first = Movie::create(Uuid::v7(), 'First');
        $hidden = Movie::create(Uuid::v7(), 'Hidden');
        $last = Movie::create(Uuid::v7(), 'Last');
        foreach ([$first, $hidden, $last] as $movie) {
            $collection->add($movie->getPublicId());
        }
        $repository = $this->createMock(PersonalMovieCollectionRepositoryInterface::class);
        $repository->method('findOwned')->willReturn($collection);
        $repository->expects(self::once())->method('save');
        $movies = $this->createMock(MovieDiscoveryReadInterface::class);
        $movies->expects(self::exactly(2))->method('moviesByPublicIds')->willReturnOnConsecutiveCalls([
            ['movie' => $first], ['movie' => $last],
        ], [
            ['movie' => $last], ['movie' => $first],
        ]);
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());
        $view = $service->reorder($owner, LibraryReadScope::none(), $collection->publicId(), $collection->revision(), [$last->getPublicId(), $first->getPublicId()]);

        self::assertSame([$last->getPublicId()->toString(), $hidden->getPublicId()->toString(), $first->getPublicId()->toString()], $collection->movieIds());
        self::assertSame(2, $view['count']);
        self::assertSame([$last, $first], array_column($view['movies'], 'movie'));
    }

    public function testAnEmptyCollectionHasNoArtworkAndNoMovies(): void
    {
        $owner = Uuid::v7();
        $collection = PersonalMovieCollection::create($owner, 'Friday Picks');
        $repository = $this->createStub(PersonalMovieCollectionRepositoryInterface::class);
        $repository->method('findOwned')->willReturn($collection);
        $movies = $this->createStub(MovieDiscoveryReadInterface::class);
        $movies->method('moviesByPublicIds')->willReturn([]);
        $service = new PersonalMovieCollectionService($repository, $movies, $this->transaction());

        $view = $service->show($owner, LibraryReadScope::none(), $collection->publicId());

        self::assertSame(0, $view['count']);
        self::assertNull($view['posterUrl']);
        self::assertSame([], $view['movies']);
    }

    private function transaction(): TransactionPortInterface
    {
        return new class () implements TransactionPortInterface {
            public function run(callable $operation): mixed
            {
                return $operation();
            }
        };
    }
}
