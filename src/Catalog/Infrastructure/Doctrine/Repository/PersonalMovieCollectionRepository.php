<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Catalog\Domain\Model\PersonalMovieCollectionState;
use App\Catalog\Domain\Repository\PersonalMovieCollectionRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\PersonalMovieCollectionEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\PersonalMovieCollectionItemEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class PersonalMovieCollectionRepository implements PersonalMovieCollectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function findOwned(Uuid $owner, PublicId $id, bool $lock = false): ?PersonalMovieCollection
    {
        $query = $this->manager->createQuery('SELECT c FROM ' . PersonalMovieCollectionEntity::class . ' c WHERE c.publicId = :id AND c.ownerId = :owner')
            ->setParameter('id', $id, 'public_id')->setParameter('owner', $owner, 'uuid');
        $query->setHint(Query::HINT_REFRESH, true);
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        $entity = $query->getOneOrNullResult();
        if ($entity === null) {
            return null;
        }
        $memberships = $this->memberships([$entity]);
        return $this->aggregate($entity, $memberships[$entity->id->toString()] ?? []);
    }

    public function searchOwned(Uuid $owner, SearchOptions $options): SearchResult
    {
        $query = $this->manager->createQueryBuilder()->from(PersonalMovieCollectionEntity::class, 'c')
            ->where('c.ownerId = :owner')->setParameter('owner', $owner, 'uuid');
        if ($options->hasQuery()) {
            $query->andWhere('LOCATE(:query, LOWER(c.name)) > 0')->setParameter('query', $options->getQuery() |> mb_strtolower(...));
        }
        $total = (int) (clone $query)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        $entities = $query->select('c')->orderBy('c.createdAt', 'DESC')->addOrderBy('c.publicId', 'ASC')
            ->setFirstResult($options->getOffset())->setMaxResults($options->getLimit())->getQuery()->getResult();
        $memberships = $this->memberships($entities);
        $collections = array_map(
            fn (PersonalMovieCollectionEntity $entity): PersonalMovieCollection => $this->aggregate($entity, $memberships[$entity->id->toString()] ?? []),
            $entities,
        );
        return SearchResult::create($collections, $total);
    }

    public function save(PersonalMovieCollection $collection): void
    {
        $entity = $this->manager->find(PersonalMovieCollectionEntity::class, $collection->id()) ?? new PersonalMovieCollectionEntity();
        $state = $collection->getState();
        $entity->id = $state->id;
        $entity->publicId = $state->publicId;
        $entity->ownerId = $state->ownerId;
        $entity->name = $state->name;
        $entity->revision = $state->revision;
        $entity->createdAt = $state->createdAt;
        $entity->updatedAt = $state->updatedAt;
        $this->manager->persist($entity);
        $existing = $this->manager->getRepository(PersonalMovieCollectionItemEntity::class)->findBy(['collectionId' => $state->id]);
        $items = [];
        foreach ($existing as $item) {
            $items[$item->movieId->toString()] = $item;
        }
        if ($state->movieIds !== []) {
            $movies = $this->manager->createQuery('SELECT m.id, m.publicId FROM ' . MovieEntity::class . ' m WHERE m.publicId IN (:ids)')
                ->setParameter('ids', $state->movieIds)->getArrayResult();
            $identities = [];
            foreach ($movies as $movie) {
                $identities[(string) $movie['publicId']] = $movie['id'];
            }
            foreach ($state->movieIds as $position => $publicId) {
                if (!isset($identities[$publicId])) {
                    continue;
                }
                $movieId = $identities[$publicId];
                $key = $movieId->toString();
                $item = $items[$key] ?? new PersonalMovieCollectionItemEntity();
                $item->collectionId = $state->id;
                $item->movieId = $movieId;
                $item->position = $position;
                $this->manager->persist($item);
                unset($items[$key]);
            }
        }
        foreach ($items as $item) {
            $this->manager->remove($item);
        }
        $this->manager->flush();
    }

    public function delete(PersonalMovieCollection $collection): void
    {
        foreach ($this->manager->getRepository(PersonalMovieCollectionItemEntity::class)->findBy(['collectionId' => $collection->id()]) as $item) {
            $this->manager->remove($item);
        }
        $entity = $this->manager->find(PersonalMovieCollectionEntity::class, $collection->id());
        if ($entity !== null) {
            $this->manager->remove($entity);
        }
        $this->manager->flush();
    }

    /**
     * @param list<PersonalMovieCollectionEntity> $entities
     * @return array<string, list<string>>
     */
    private function memberships(array $entities): array
    {
        if ($entities === []) {
            return [];
        }
        $ids = array_map(static fn (PersonalMovieCollectionEntity $entity): string => $entity->id->toString(), $entities);
        $rows = $this->manager->createQueryBuilder()
            ->select('i.collectionId AS collectionId', 'm.publicId AS moviePublicId')
            ->from(PersonalMovieCollectionItemEntity::class, 'i')
            ->join(MovieEntity::class, 'm', 'WITH', 'm.id = i.movieId')
            ->where('i.collectionId IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('i.collectionId')->addOrderBy('i.position')->addOrderBy('m.publicId')
            ->getQuery()->getArrayResult();
        $memberships = [];
        foreach ($rows as $row) {
            $memberships[(string) $row['collectionId']][] = (string) $row['moviePublicId'];
        }
        return $memberships;
    }

    /** @param list<string> $movieIds */
    private function aggregate(PersonalMovieCollectionEntity $entity, array $movieIds): PersonalMovieCollection
    {
        return PersonalMovieCollection::reconstitute(new PersonalMovieCollectionState(
            id: $entity->id,
            publicId: $entity->publicId,
            ownerId: $entity->ownerId,
            name: $entity->name,
            revision: $entity->revision,
            movieIds: $movieIds,
            createdAt: $entity->createdAt,
            updatedAt: $entity->updatedAt,
        ));
    }
}
