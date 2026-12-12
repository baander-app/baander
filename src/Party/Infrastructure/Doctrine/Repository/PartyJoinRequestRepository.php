<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\PartyJoinRequestState;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Infrastructure\Doctrine\Entity\PartyJoinRequestEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

final class PartyJoinRequestRepository implements PartyJoinRequestRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyJoinRequest $request): void
    {
        if ($this->entityManager->find(PartyJoinRequestEntity::class, $request->getId()) !== null) {
            return;
        }

        $this->entityManager->persist(new PartyJoinRequestEntity(
            $request->getId(),
            $request->getUserId(),
            $request->getSessionId(),
            $request->getCreatedAt(),
        ));
        $this->entityManager->flush();
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyJoinRequest
    {
        $entity = $this->entityManager
            ->getRepository(PartyJoinRequestEntity::class)
            ->findOneBy(['userId' => $userId, 'sessionId' => $sessionId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function delete(PartyJoinRequest $request): void
    {
        $entity = $this->entityManager->find(PartyJoinRequestEntity::class, $request->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function toDomain(PartyJoinRequestEntity $entity): PartyJoinRequest
    {
        return PartyJoinRequest::reconstitute(new PartyJoinRequestState(
            id: $entity->getId(),
            userId: $entity->getUserId(),
            sessionId: $entity->getSessionId(),
            createdAt: $entity->getCreatedAt(),
        ));
    }
}
