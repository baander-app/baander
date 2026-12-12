<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyBar;
use App\Party\Domain\Model\PartyBarState;
use App\Party\Domain\Repository\PartyBarRepositoryInterface;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Infrastructure\Doctrine\Entity\PartyBarEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

final class PartyBarRepository implements PartyBarRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyBar $bar): void
    {
        if ($this->entityManager->find(PartyBarEntity::class, $bar->getId()) !== null) {
            return;
        }

        $this->entityManager->persist(new PartyBarEntity(
            $bar->getId(),
            $bar->getUserId(),
            $bar->getSessionId(),
            $bar->getSource()->value,
            $bar->getCreatedAt(),
        ));
        $this->entityManager->flush();
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyBar
    {
        $entity = $this->entityManager
            ->getRepository(PartyBarEntity::class)
            ->findOneBy(['userId' => $userId, 'sessionId' => $sessionId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function delete(PartyBar $bar): void
    {
        $entity = $this->entityManager->find(PartyBarEntity::class, $bar->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function toDomain(PartyBarEntity $entity): PartyBar
    {
        return PartyBar::reconstitute(new PartyBarState(
            id: $entity->getId(),
            userId: $entity->getUserId(),
            sessionId: $entity->getSessionId(),
            source: BarSource::from($entity->getSource()),
            createdAt: $entity->getCreatedAt(),
        ));
    }
}
