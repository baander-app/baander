<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\PartyRoomState;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Infrastructure\Doctrine\Entity\PartyRoomEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class PartyRoomRepository implements PartyRoomRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyRoom $room): void
    {
        $entity = $this->entityManager->find(PartyRoomEntity::class, $room->getId())
            ?? new PartyRoomEntity($room->getId(), $room->getPublicId(), $room->getOwnerUserId(), $room->getName(), $room->getCreatedAt());
        $entity->setName($room->getName());
        $entity->setUpdatedAt($room->getUpdatedAt());
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function findByUuid(Uuid $uuid): ?PartyRoom
    {
        $entity = $this->entityManager->find(PartyRoomEntity::class, $uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByPublicId(PublicId $publicId): ?PartyRoom
    {
        $entity = $this->entityManager
            ->getRepository(PartyRoomEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByOwner(Uuid $ownerUserId): array
    {
        /** @var list<PartyRoomEntity> $entities */
        $entities = $this->entityManager
            ->getRepository(PartyRoomEntity::class)
            ->findBy(['ownerUserId' => $ownerUserId], ['createdAt' => 'ASC', 'id' => 'ASC']);

        return array_map($this->toDomain(...), $entities);
    }

    public function lock(Uuid $uuid): ?PartyRoom
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Lock a party room inside the transaction that changes it.');
        }

        // SQL because DQL's row lock is FOR UPDATE, which also conflicts with the FOR KEY SHARE an
        // insert into party_room_members takes on the room through its foreign key: a party's
        // turn that remembers an invitee would wait for a start in the room, and the room's
        // deletion, which locks the room's parties next, would wait for that turn.
        $locked = $connection->fetchOne('SELECT 1 FROM party_rooms WHERE id = :id FOR NO KEY UPDATE', ['id' => $uuid->toString()]);
        if ($locked === false) {
            return null;
        }

        // The refresh hint overwrites a room entity loaded before the lock, which find() would
        // return as it was loaded.
        $entity = $this->entityManager
            ->createQuery('SELECT room FROM ' . PartyRoomEntity::class . ' room WHERE room.id = :id')
            ->setParameter('id', $uuid, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof PartyRoomEntity ? $this->toDomain($entity) : null;
    }

    public function delete(PartyRoom $room): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Delete a party room inside the transaction that holds its lock.');
        }

        // SQL because the deletes cascade in the database: the ended parties take their own rows
        // with them, and the room its remembered people, while fk_party_sessions_room_id detaches
        // a running party. The parties are locked first, in ID order, because the room's DELETE
        // would otherwise lock the room's row against the FOR KEY SHARE a party's turn takes when
        // it remembers an invitee, while the cascade waits for that turn's party row.
        $parameters = ['room' => $room->getId()->toString()];
        $connection->executeQuery('SELECT id FROM party_sessions WHERE room_id = :room ORDER BY id FOR UPDATE', $parameters)->free();
        $connection->executeStatement('DELETE FROM party_sessions WHERE room_id = :room AND ended_at IS NOT NULL', $parameters);
        $connection->executeStatement('DELETE FROM party_rooms WHERE id = :room', $parameters);

        $entity = $this->entityManager->find(PartyRoomEntity::class, $room->getId());
        if ($entity !== null) {
            $this->entityManager->detach($entity);
        }
    }

    private function toDomain(PartyRoomEntity $entity): PartyRoom
    {
        return PartyRoom::reconstitute(new PartyRoomState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            ownerUserId: $entity->getOwnerUserId(),
            name: $entity->getName(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        ));
    }
}
