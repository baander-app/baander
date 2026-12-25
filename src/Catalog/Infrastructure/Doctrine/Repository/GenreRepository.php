<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Domain\Model\Genre;
use App\Catalog\Domain\Model\GenreState;
use App\Catalog\Domain\ReadModel\GenreReadView;
use App\Catalog\Domain\Repository\GenreRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreAlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreMovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\ImportIdentity\ImportIdentityLock;
use App\Catalog\Infrastructure\Doctrine\Query\CatalogReadScopeQuery;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Pure domain repository for genres.
 */
final class GenreRepository implements GenreRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?GenreReadView
    {
        $entities = $this->visibleQuery($scope)
            ->andWhere('g.publicId = :id')
            ->setParameter('id', $publicId->toString())
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope)[0] ?? null;
    }

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?GenreReadView
    {
        $entities = $this->visibleQuery($scope)
            ->andWhere('g.id = :id')
            ->setParameter('id', $uuid)
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope)[0] ?? null;
    }

    public function findVisibleBySlug(string $slug, LibraryReadScope $scope): ?GenreReadView
    {
        $entities = $this->visibleQuery($scope)
            ->andWhere('g.slug = :slug')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope)[0] ?? null;
    }

    public function findVisibleChildren(Uuid $parentId, LibraryReadScope $scope): array
    {
        if ($this->findVisibleByUuid($parentId, $scope) === null) {
            return [];
        }

        $entities = $this->visibleQuery($scope)
            ->andWhere('g.parent = :parentId')
            ->setParameter('parentId', $parentId)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope);
    }

    public function findVisibleRootGenres(LibraryReadScope $scope): array
    {
        $qb = $this->visibleQuery($scope);
        if ($scope->isUnrestricted()) {
            $qb->andWhere('g.parent IS NULL');
        } else {
            $visibleParents = $this->visibleQuery($scope, 'visible_parent')
                ->select('visible_parent.id')
                ->andWhere('visible_parent.id = g.parent');
            $qb->andWhere('g.parent IS NULL OR NOT EXISTS (' . $visibleParents->getDQL() . ')');
        }
        $entities = $qb->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope);
    }

    public function findAllVisible(LibraryReadScope $scope): array
    {
        $entities = $this->visibleQuery($scope)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $this->toVisibleReadViews($entities, $scope);
    }

    public function countVisible(LibraryReadScope $scope): int
    {
        return (int) $this->visibleQuery($scope)
            ->select('COUNT(g.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function visibleQuery(LibraryReadScope $scope, string $alias = 'g'): QueryBuilder
    {
        $qb = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->createQueryBuilder($alias);
        CatalogReadScopeQuery::apply($qb, $scope, 'genre', $alias);

        return $qb;
    }

    /**
     * @param GenreEntity[] $entities
     * @return GenreReadView[]
     */
    private function toVisibleReadViews(array $entities, LibraryReadScope $scope): array
    {
        $visibleParentIds = [];
        if (!$scope->isUnrestricted()) {
            $parentIds = [];
            foreach ($entities as $entity) {
                $parentId = $entity->getParent()?->getId();
                if ($parentId !== null) {
                    $parentIds[$parentId->toString()] = $parentId;
                }
            }
            if ($parentIds !== []) {
                $visibleParents = $this->visibleQuery($scope)
                    ->andWhere('g.id IN (:parentIds)')
                    ->setParameter('parentIds', array_values($parentIds))
                    ->getQuery()
                    ->getResult();
                foreach ($visibleParents as $parent) {
                    $visibleParentIds[$parent->getId()->toString()] = true;
                }
            }
        }

        return array_map(static function (GenreEntity $entity) use ($scope, $visibleParentIds): GenreReadView {
            $parentId = $entity->getParent()?->getId();
            if ($parentId !== null && !$scope->isUnrestricted() && !isset($visibleParentIds[$parentId->toString()])) {
                $parentId = null;
            }

            return new GenreReadView(
                $entity->getId(),
                $entity->getName(),
                $entity->getSlug(),
                $parentId,
                $entity->getMbid(),
                $entity->getPublicId(),
                $parentId !== null ? $entity->getParent()->getPublicId() : null,
            );
        }, $entities);
    }

    public function save(Genre $genre): void
    {
        $entity = $this->findEntityOrCreate($genre);
        $this->syncToEntity($genre, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function persist(Genre $genre): void
    {
        $entity = $this->findEntityOrCreate($genre);
        $this->syncToEntity($genre, $entity);
        $this->entityManager->persist($entity);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    public function findByPublicId(PublicId $publicId): ?Genre
    {
        $entity = $this->entityManager->getRepository(GenreEntity::class)->findOneBy(['publicId' => $publicId->toString()]);

        return $entity === null ? null : $this->toDomain($entity);
    }

    public function findByUuid(Uuid $uuid): ?Genre
    {
        $entity = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findBySlug(string $slug): ?Genre
    {
        $entity = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->findOneBy(['slug' => $slug]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    /**
     * @return Genre[]
     */
    public function findChildren(Uuid $parentId): array
    {
        $entities = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->findBy(
                ['parent' => $parentId],
                ['name' => 'ASC'],
            );

        return array_map(fn (GenreEntity $entity) => $this->toDomain($entity), $entities);
    }

    /**
     * @return Genre[]
     */
    public function findRootGenres(): array
    {
        $entities = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->findBy(
                ['parent' => null],
                ['name' => 'ASC'],
            );

        return array_map(fn (GenreEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function count(): int
    {
        return (int) $this->entityManager
            ->getRepository(GenreEntity::class)
            ->count([]);
    }

    public function delete(Genre $genre): void
    {
        $entity = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->find($genre->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    public function findAll(): array
    {
        $entities = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->findBy([], ['name' => 'ASC']);

        return array_map(fn (GenreEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function isDescendantOf(Uuid $parentId, Uuid $childId): bool
    {
        $visited = [];
        $currentId = $childId;

        while ($currentId !== null) {
            if ($currentId->equals($parentId)) {
                return true;
            }

            $hash = $currentId->toString();
            if (isset($visited[$hash])) {
                break;
            }
            $visited[$hash] = true;

            $entity = $this->entityManager
                ->getRepository(GenreEntity::class)
                ->find($currentId);

            $currentId = $entity?->getParent()?->getId();
        }

        return false;
    }

    public function tagSong(Uuid $songId, array $names): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($songId, $names): bool {
            if ($this->entityManager->getRepository(SongEntity::class)->find($songId) === null) {
                return false;
            }
            foreach ($this->findOrCreateForImport($names) as $genreId) {
                $this->addSongToGenre($genreId, $songId);
            }

            return true;
        });
    }

    public function findOrCreateForImport(array $names): array
    {
        if ($names === []) {
            return [];
        }
        ImportIdentityLock::acquire(
            $this->entityManager->getConnection(),
            array_map(fn (string $name): string => ImportIdentityLock::genreKey($this->generateSlug($name)), $names),
        );

        // The finders do not see a genre persisted earlier in this call, so names sharing a slug
        // reuse the first one's genre.
        $genres = [];
        $created = false;
        $ids = [];
        foreach ($names as $name) {
            $slug = $this->generateSlug($name);
            $genre = $genres[$slug] ?? $this->findTaggedGenre($name, $slug);
            if ($genre === null) {
                $genre = self::newTaggedGenre($name, $slug);
                $this->entityManager->persist($genre);
                $created = true;
            }
            $genres[$slug] = $genre;
            $ids[$name] = $genre->getId();
        }
        if ($created) {
            $this->entityManager->flush();
        }

        return $ids;
    }

    /**
     * The genre a tag names: the one with its slug, else the one whose name equals it ignoring
     * case. These are the two keys a new genre could collide on, uniq_genres_slug and
     * uniq_genres_name_lower, and the name is compared with PostgreSQL's lower(), as that index
     * does. Each lookup is a statement of its own, so after an import lock it reads, under READ
     * COMMITTED, what the transaction that held the lock committed.
     */
    private function findTaggedGenre(string $name, string $slug): ?GenreEntity
    {
        $repository = $this->entityManager->getRepository(GenreEntity::class);

        return $repository->findOneBy(['slug' => $slug])
            ?? $repository->createQueryBuilder('g')
                ->where('LOWER(g.name) = LOWER(:name)')
                ->setParameter('name', trim($name))
                ->getQuery()
                ->getOneOrNullResult();
    }

    private static function newTaggedGenre(string $name, string $slug): GenreEntity
    {
        $genre = Genre::create($name |> trim(...) |> ucfirst(...), $slug);

        return new GenreEntity(
            $genre->getName(),
            $genre->getSlug(),
            null,
            $genre->getMbid(),
            id: $genre->getId(),
            publicId: $genre->getPublicId(),
        );
    }

    private function generateSlug(string $name): string
    {
        // One rule for the stored slug and the import lock key, so they never drift apart.
        return ImportIdentityLock::genreSlug($name);
    }

    // --- Internal ---

    private function findEntityOrCreate(Genre $genre): GenreEntity
    {
        $existing = $this->entityManager
            ->getRepository(GenreEntity::class)
            ->find($genre->getId());

        if ($existing !== null) {
            return $existing;
        }

        $parentEntity = $genre->getParent() !== null
            ? $this->entityManager->getRepository(GenreEntity::class)->find($genre->getParent())
            : null;

        return new GenreEntity(
            $genre->getName(),
            $genre->getSlug(),
            $parentEntity,
            $genre->getMbid(),
            id: $genre->getId(),
            publicId: $genre->getPublicId(),
        );
    }

    private function toDomain(GenreEntity $entity): Genre
    {
        $id = $entity->getId();
        $publicId = $entity->getPublicId();
        $name = $entity->getName();
        $slug = $entity->getSlug();
        $mbid = $entity->getMbid();
        $parentId = $entity->getParent()?->getId();
        $parentPublicId = $entity->getParent()?->getPublicId();

        return Genre::reconstitute(new GenreState(
            id: $id,
            publicId: $publicId,
            name: $name,
            slug: $slug,
            mbid: $mbid,
            parent: $parentId,
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            parentPublicId: $parentPublicId,
        ));
    }

    private function syncToEntity(Genre $genre, GenreEntity $entity): void
    {
        $entity->setName($genre->getName());
        $entity->setSlug($genre->getSlug());
        $entity->setMbid($genre->getMbid());

        if ($genre->getParent() !== null) {
            $parentEntity = $this->entityManager
                ->getRepository(GenreEntity::class)
                ->find($genre->getParent());
            $entity->setParent($parentEntity);
        } else {
            $entity->setParent(null);
        }
    }

    public function addSongToGenre(Uuid $genreId, Uuid $songId): bool
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $songEntity = $this->entityManager->getRepository(SongEntity::class)->find($songId);

        if ($genreEntity === null || $songEntity === null) {
            return false;
        }

        $existing = $this->entityManager->getRepository(GenreSongEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'song' => $songEntity,
        ]);

        if ($existing !== null) {
            return true;
        }

        $this->entityManager->persist(new GenreSongEntity($genreEntity, $songEntity));
        $this->entityManager->flush();

        return true;
    }

    public function removeSongFromGenre(Uuid $genreId, Uuid $songId): bool
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $songEntity = $this->entityManager->getRepository(SongEntity::class)->find($songId);

        if ($genreEntity === null || $songEntity === null) {
            return false;
        }

        $existing = $this->entityManager->getRepository(GenreSongEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'song' => $songEntity,
        ]);

        if ($existing !== null) {
            $this->entityManager->remove($existing);
            $this->entityManager->flush();
        }

        return true;
    }

    public function addAlbumToGenre(Uuid $genreId, Uuid $albumId): bool
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $albumEntity = $this->entityManager->getRepository(AlbumEntity::class)->find($albumId);

        if ($genreEntity === null || $albumEntity === null) {
            return false;
        }

        $existing = $this->entityManager->getRepository(GenreAlbumEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'album' => $albumEntity,
        ]);

        if ($existing !== null) {
            return true;
        }

        $this->entityManager->persist(new GenreAlbumEntity($genreEntity, $albumEntity));
        $this->entityManager->flush();

        return true;
    }

    public function removeAlbumFromGenre(Uuid $genreId, Uuid $albumId): bool
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $albumEntity = $this->entityManager->getRepository(AlbumEntity::class)->find($albumId);

        if ($genreEntity === null || $albumEntity === null) {
            return false;
        }

        $existing = $this->entityManager->getRepository(GenreAlbumEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'album' => $albumEntity,
        ]);

        if ($existing !== null) {
            $this->entityManager->remove($existing);
            $this->entityManager->flush();
        }

        return true;
    }

    public function addMovieToGenre(Uuid $genreId, Uuid $movieId): void
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $movieEntity = $this->entityManager->getRepository(MovieEntity::class)->find($movieId);

        if ($genreEntity === null || $movieEntity === null) {
            return;
        }

        $existing = $this->entityManager->getRepository(GenreMovieEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'movie' => $movieEntity,
        ]);

        if ($existing !== null) {
            return;
        }

        $this->entityManager->persist(new GenreMovieEntity($genreEntity, $movieEntity));
        $this->entityManager->flush();
    }

    public function removeMovieFromGenre(Uuid $genreId, Uuid $movieId): void
    {
        $genreEntity = $this->entityManager->getRepository(GenreEntity::class)->find($genreId);
        $movieEntity = $this->entityManager->getRepository(MovieEntity::class)->find($movieId);

        if ($genreEntity === null || $movieEntity === null) {
            return;
        }

        $existing = $this->entityManager->getRepository(GenreMovieEntity::class)->findOneBy([
            'genre' => $genreEntity,
            'movie' => $movieEntity,
        ]);

        if ($existing !== null) {
            $this->entityManager->remove($existing);
            $this->entityManager->flush();
        }
    }
}
