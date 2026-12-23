<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyParticipantState;
use App\Party\Domain\Repository\PartyParticipantRepositoryInterface;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Party\Infrastructure\Doctrine\Entity\PartyParticipantEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class PartyParticipantRepository implements PartyParticipantRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyParticipant $participant): void
    {
        $entity = $this->findEntityOrCreate($participant);
        $this->syncToEntity($participant, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyParticipant
    {
        // The refresh hint overwrites a participant entity that is already managed with the stored
        // row. Without it the query finds the row but returns the entity as it was loaded, and a
        // participation decided on that under the party's lock can be written as no change at all.
        $entity = $this->entityManager
            ->createQuery(
                'SELECT participant FROM ' . PartyParticipantEntity::class . ' participant'
                . ' WHERE participant.userId = :user AND participant.sessionId = :session',
            )
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('session', $sessionId, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof PartyParticipantEntity ? $this->toDomain($entity) : null;
    }

    public function findMembersBySession(Uuid $sessionId): array
    {
        // Refreshed for the same reason as in findByUserAndSession().
        /** @var list<PartyParticipantEntity> $entities */
        $entities = $this->entityManager
            ->createQuery(
                'SELECT participant FROM ' . PartyParticipantEntity::class . ' participant'
                . ' WHERE participant.sessionId = :session'
                . ' AND (participant.leftAt IS NULL OR participant.leftReason = :partyEnded)'
                . ' ORDER BY participant.joinedAt, participant.id',
            )
            ->setParameter('session', $sessionId, 'uuid')
            ->setParameter('partyEnded', LeaveReason::PartyEnded->value)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    public function countLiveBySession(Uuid $sessionId): int
    {
        return (int) $this->entityManager
            ->createQuery(
                'SELECT COUNT(participant.id) FROM ' . PartyParticipantEntity::class . ' participant'
                . ' WHERE participant.sessionId = :session AND participant.leftAt IS NULL',
            )
            ->setParameter('session', $sessionId, 'uuid')
            ->getSingleScalarResult();
    }

    public function findBySessions(array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        // Refreshed for the same reason as in findByUserAndSession().
        /** @var list<PartyParticipantEntity> $entities */
        $entities = $this->entityManager
            ->createQuery(
                'SELECT participant FROM ' . PartyParticipantEntity::class . ' participant'
                . ' WHERE participant.sessionId IN (:sessions)',
            )
            ->setParameter('sessions', array_map(static fn (Uuid $id): string => $id->toString(), $sessionIds), ArrayParameterType::STRING)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    private function findEntityOrCreate(PartyParticipant $participant): PartyParticipantEntity
    {
        $existing = $this->entityManager->find(PartyParticipantEntity::class, $participant->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new PartyParticipantEntity(
            $participant->getId(),
            $participant->getPublicId(),
            $participant->getUserId(),
            $participant->getSessionId(),
            $participant->getJoinedAt(),
            $participant->getMemberState()->value,
        );
    }

    private function toDomain(PartyParticipantEntity $entity): PartyParticipant
    {
        return PartyParticipant::reconstitute(new PartyParticipantState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            userId: $entity->getUserId(),
            sessionId: $entity->getSessionId(),
            joinedAt: $entity->getJoinedAt(),
            leftAt: $entity->getLeftAt(),
            leaveReason: self::leaveReason($entity->getLeftReason()),
            memberState: MemberState::from($entity->getMemberState()),
            followDevice: $entity->getFollowDevice(),
            leaseExpiresAt: $entity->getLeaseExpiresAt(),
            audioProfileId: $entity->getAudioProfileId(),
            subtitleTrackId: $entity->getSubtitleTrackId(),
            updatedAt: $entity->getUpdatedAt(),
            syncHealth: self::syncHealth($entity->getSyncHealth()),
            itemLoaded: $entity->isItemLoaded(),
            holdUsed: $entity->isHoldUsed(),
            reportedPosition: $entity->getReportedPosition(),
            reportedDrift: $entity->getReportedDrift(),
        ));
    }

    private static function leaveReason(?string $reason): ?LeaveReason
    {
        return $reason === null ? null : LeaveReason::from($reason);
    }

    private static function syncHealth(?string $health): ?SyncHealth
    {
        return $health === null ? null : SyncHealth::from($health);
    }

    private function syncToEntity(PartyParticipant $participant, PartyParticipantEntity $entity): void
    {
        $state = $participant->getState();
        $entity->setJoinedAt($state->joinedAt);
        $entity->setLeftAt($state->leftAt);
        $entity->setLeftReason($state->leaveReason?->value);
        $entity->setMemberState($state->memberState->value);
        $entity->setFollowDevice($state->followDevice);
        $entity->setLeaseExpiresAt($state->leaseExpiresAt);
        $entity->setAudioProfileId($state->audioProfileId);
        $entity->setSubtitleTrackId($state->subtitleTrackId);
        $entity->setUpdatedAt($state->updatedAt);
        $entity->setSyncHealth($state->syncHealth?->value);
        $entity->setItemLoaded($state->itemLoaded);
        $entity->setHoldUsed($state->holdUsed);
        $entity->setReportedPosition($state->reportedPosition);
        $entity->setReportedDrift($state->reportedDrift);
    }
}
