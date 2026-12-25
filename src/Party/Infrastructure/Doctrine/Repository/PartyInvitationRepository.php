<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyInvitationState;
use App\Party\Domain\Repository\PartyInvitationRepositoryInterface;
use App\Party\Infrastructure\Doctrine\Entity\PartyInvitationEntity;
use App\Party\Infrastructure\Doctrine\Entity\SyncedPartySessionEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class PartyInvitationRepository implements PartyInvitationRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyInvitation $invitation): void
    {
        if ($this->entityManager->find(PartyInvitationEntity::class, $invitation->getId()) !== null) {
            $this->entityManager->createQuery(
                'UPDATE ' . PartyInvitationEntity::class . ' invitation SET invitation.declinedAt = :declinedAt'
                . ' WHERE invitation.id = :id',
            )
                ->setParameter('declinedAt', $invitation->getDeclinedAt(), Types::DATETIME_IMMUTABLE)
                ->setParameter('id', $invitation->getId(), 'uuid')
                ->execute();

            return;
        }

        $this->entityManager->persist(new PartyInvitationEntity(
            $invitation->getId(),
            $invitation->getUserId(),
            $this->entityManager->getReference(SyncedPartySessionEntity::class, $invitation->getSessionId()),
            $invitation->getCreatedAt(),
            $invitation->getDeclinedAt(),
        ));
        $this->entityManager->flush();
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyInvitation
    {
        $entity = $this->entityManager->createQuery(
            'SELECT invitation FROM ' . PartyInvitationEntity::class . ' invitation'
            . ' WHERE invitation.userId = :user AND invitation.session = :session',
        )
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('session', $sessionId, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof PartyInvitationEntity ? $this->toDomain($entity) : null;
    }

    public function countBySession(Uuid $sessionId): int
    {
        return (int) $this->entityManager->createQuery(
            'SELECT COUNT(invitation.id) FROM ' . PartyInvitationEntity::class . ' invitation'
            . ' WHERE invitation.session = :session',
        )
            ->setParameter('session', $sessionId, 'uuid')
            ->getSingleScalarResult();
    }

    public function delete(PartyInvitation $invitation): void
    {
        $entity = $this->entityManager->find(PartyInvitationEntity::class, $invitation->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function toDomain(PartyInvitationEntity $entity): PartyInvitation
    {
        return PartyInvitation::reconstitute(new PartyInvitationState(
            id: $entity->getId(),
            userId: $entity->getUserId(),
            sessionId: $entity->getSessionId(),
            createdAt: $entity->getCreatedAt(),
            declinedAt: $entity->getDeclinedAt(),
        ));
    }
}
