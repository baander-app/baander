<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Application\Port\PersonalMovieCollectionPortInterface;
use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Catalog\Domain\Repository\PersonalMovieCollectionRepositoryInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * @phpstan-import-type CollectionSummary from PersonalMovieCollectionPortInterface
 * @phpstan-import-type CollectionView from PersonalMovieCollectionPortInterface
 * @phpstan-import-type MovieRow from \App\Catalog\Application\Port\MemberVideoCatalogReadInterface
 */
final readonly class PersonalMovieCollectionService implements PersonalMovieCollectionPortInterface
{
    public function __construct(
        private PersonalMovieCollectionRepositoryInterface $collections,
        private MovieDiscoveryReadInterface $movies,
        private TransactionPortInterface $transaction,
    ) {
    }

    public function search(Uuid $owner, LibraryReadScope $scope, SearchOptions $options): SearchResult
    {
        $result = $this->collections->searchOwned($owner, $options);
        $ids = [];
        foreach ($result->getItems() as $collection) {
            foreach ($collection->movieIds() as $id) {
                $ids[$id] = true;
            }
        }
        $publicIds = array_keys($ids);
        $posters = $this->movies->visibleMoviePosters($publicIds, $scope);
        $views = [];
        foreach ($result->getItems() as $collection) {
            $positions = $collection->movieIds() |> array_flip(...);
            $visible = array_intersect_key($positions, $posters);
            $first = array_key_first($visible);
            $views[] = self::summary($collection, count($visible), $first === null ? null : $posters[$first]);
        }
        return SearchResult::create($views, $result->getTotal());
    }

    public function show(Uuid $owner, LibraryReadScope $scope, PublicId $id): array
    {
        return $this->view($this->owned($owner, $id), $scope);
    }

    public function create(Uuid $owner, LibraryReadScope $scope, string $name): array
    {
        try {
            $collection = PersonalMovieCollection::create($owner, $name);
        } catch (\InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
        $this->transaction->run(fn () => $this->collections->save($collection));
        return $this->view($collection, $scope);
    }

    public function rename(Uuid $owner, LibraryReadScope $scope, PublicId $id, string $name): array
    {
        return $this->change($owner, $scope, $id, static fn (PersonalMovieCollection $collection) => $collection->rename($name));
    }

    public function delete(Uuid $owner, PublicId $id): void
    {
        $this->transaction->run(fn () => $this->collections->delete($this->owned($owner, $id, true)));
    }

    public function addMovie(Uuid $owner, LibraryReadScope $scope, PublicId $id, PublicId $movie): array
    {
        return $this->change($owner, $scope, $id, function (PersonalMovieCollection $collection) use ($owner, $scope, $movie): void {
            $this->visibleMovie($owner, $scope, $movie);
            $collection->add($movie);
        });
    }

    public function removeMovie(Uuid $owner, LibraryReadScope $scope, PublicId $id, PublicId $movie): array
    {
        return $this->change($owner, $scope, $id, function (PersonalMovieCollection $collection) use ($owner, $scope, $movie): void {
            $this->visibleMovie($owner, $scope, $movie);
            $collection->remove($movie);
        });
    }

    public function reorder(Uuid $owner, LibraryReadScope $scope, PublicId $id, int $revision, array $movieIds): array
    {
        return $this->change($owner, $scope, $id, function (PersonalMovieCollection $collection) use ($owner, $scope, $revision, $movieIds): void {
            if ($collection->revision() !== $revision) {
                throw new ConflictException('The collection has changed. Reload it before reordering.');
            }
            $visible = $this->movies->moviesByPublicIds(array_map(PublicId::fromString(...), $collection->movieIds()), $scope, $owner);
            $visibleIds = array_map(static fn (array $movie): PublicId => $movie['movie']->getPublicId(), $visible);
            try {
                $collection->reorder($movieIds, $visibleIds);
            } catch (\InvalidArgumentException $error) {
                throw new ConflictException('The collection has changed. Reload it before reordering.', previous: $error);
            }
        });
    }

    /**
     * @param callable(PersonalMovieCollection):void $operation
     * @return CollectionView
     */
    private function change(Uuid $owner, LibraryReadScope $scope, PublicId $id, callable $operation): array
    {
        try {
            $collection = $this->transaction->run(function () use ($owner, $id, $operation): PersonalMovieCollection {
                $collection = $this->owned($owner, $id, true);
                $operation($collection);
                $this->collections->save($collection);
                return $collection;
            });
        } catch (\InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
        return $this->view($collection, $scope);
    }

    private function owned(Uuid $owner, PublicId $id, bool $lock = false): PersonalMovieCollection
    {
        return $this->collections->findOwned($owner, $id, $lock) ?? throw new NotFoundException('Movie collection not found.');
    }

    private function visibleMovie(Uuid $owner, LibraryReadScope $scope, PublicId $movie): void
    {
        if ($this->movies->moviesByPublicIds([$movie], $scope, $owner) === []) {
            throw new NotFoundException('Movie not found.');
        }
    }

    /** @return CollectionView */
    private function view(PersonalMovieCollection $collection, LibraryReadScope $scope): array
    {
        $movies = $this->movies->moviesByPublicIds(array_map(PublicId::fromString(...), $collection->movieIds()), $scope, $collection->ownerId());
        return self::collectionView($collection, $movies);
    }

    /**
     * @param list<MovieRow> $movies
     * @return CollectionView
     */
    private static function collectionView(PersonalMovieCollection $collection, array $movies): array
    {
        return self::summary($collection, count($movies), $movies === [] ? null : $movies[0]['movie']->getPosterUrl())
            + ['movies' => $movies];
    }

    /** @return CollectionSummary */
    private static function summary(PersonalMovieCollection $collection, int $count, ?string $posterUrl): array
    {
        return [
            'publicId' => $collection->publicId()->toString(),
            'name' => $collection->getName(),
            'revision' => $collection->revision(),
            'count' => $count,
            'posterUrl' => $posterUrl,
        ];
    }
}
