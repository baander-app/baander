<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Infrastructure\Doctrine\Entity\PartyParticipantEntity;
use App\Party\Infrastructure\Doctrine\Entity\SyncedPartySessionEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class SyncedPartySessionRepository implements SyncedPartySessionRepositoryInterface
{
    /**
     * Seeds the hash of the one advisory key every party creation takes, keeping it apart from
     * the application's other advisory locks; a hash collision only makes unrelated work wait.
     */
    private const int CREATIONS_LOCK_SEED = 20261212170000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(SyncedPartySession $session): void
    {
        $entity = $this->findEntityOrCreate($session);
        $this->syncToEntity($session, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function persist(SyncedPartySession $session): void
    {
        $entity = $this->findEntityOrCreate($session);
        $this->syncToEntity($session, $entity);
        $this->entityManager->persist($entity);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    public function findByUuid(Uuid $uuid): ?SyncedPartySession
    {
        $entity = $this->entityManager
            ->getRepository(SyncedPartySessionEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function lockByUuid(Uuid $uuid): ?SyncedPartySession
    {
        // One statement locks the row and reads it, so a second change of the same party waits
        // here and then reads what the first committed. The refresh hint overwrites a session
        // entity loaded before the lock, which find() would return as it was loaded. FOR UPDATE,
        // the row lock DQL has, also holds back an insert of a row that refers to the session,
        // since its foreign key takes FOR KEY SHARE on this row; a row added to a party while
        // its membership changes is meant to wait for the change.
        $entity = $this->entityManager
            ->createQuery('SELECT session FROM ' . SyncedPartySessionEntity::class . ' session WHERE session.id = :id')
            ->setParameter('id', $uuid, 'uuid')
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof SyncedPartySessionEntity ? $this->toDomain($entity) : null;
    }

    public function findByPublicId(PublicId $publicId): ?SyncedPartySession
    {
        $entity = $this->entityManager
            ->getRepository(SyncedPartySessionEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function lockCreations(): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            // Outside a transaction the lock would end with its own statement and serialize nothing.
            throw new \LogicException('Lock party creations inside the transaction that creates the party.');
        }

        // SQL because DQL has no advisory lock. Not a lock on party_sessions: playback and
        // membership changes write its rows, and they must not queue behind a creation.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, ' . self::CREATIONS_LOCK_SEED . '))',
            ['key' => 'party_creations'],
        )->free();
    }

    public function findRunningInRoom(Uuid $roomId): ?SyncedPartySession
    {
        $entity = $this->entityManager
            ->createQuery('SELECT session FROM ' . SyncedPartySessionEntity::class . ' session WHERE session.roomId = :room AND session.endedAt IS NULL ORDER BY session.createdAt ASC')
            ->setParameter('room', $roomId, 'uuid')
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $entity instanceof SyncedPartySessionEntity ? $this->toDomain($entity) : null;
    }

    public function countRunning(): int
    {
        return (int) $this->entityManager
            ->createQuery('SELECT COUNT(session.id) FROM ' . SyncedPartySessionEntity::class . ' session WHERE session.endedAt IS NULL')
            ->getSingleScalarResult();
    }

    public function findRunning(): array
    {
        // SQL because DQL has no clock_timestamp(), which every turn on a party reads its now from.
        // A party without a deadline compares to NULL, which has nothing due.
        $connection = $this->entityManager->getConnection();
        $rows = $connection->fetchAllAssociative(
            'SELECT id, revision, COALESCE(deadline_at <= clock_timestamp(), FALSE) AS due FROM party_sessions WHERE ended_at IS NULL',
        );

        return array_map(
            static fn (array $row): array => [
                'id' => Uuid::fromString((string) $row['id']),
                'revision' => (int) $row['revision'],
                'due' => $connection->convertToPHPValue($row['due'], Types::BOOLEAN) === true,
            ],
            $rows,
        );
    }

    /**
     * The host joins as a participant at the session's creation, so the live participants alone
     * name everyone who belongs to the session.
     *
     * @return SyncedPartySession[]
     */
    public function findActiveSessionsForMember(Uuid $userId): array
    {
        /** @var list<SyncedPartySessionEntity> $entities */
        $entities = $this->entityManager->createQuery(
            'SELECT session FROM ' . SyncedPartySessionEntity::class . ' session'
            . ' WHERE session.endedAt IS NULL'
            . ' AND EXISTS (SELECT participant.id FROM ' . PartyParticipantEntity::class . ' participant'
            . ' WHERE participant.sessionId = session.id AND participant.userId = :user AND participant.leftAt IS NULL)'
            . ' ORDER BY session.createdAt ASC, session.id ASC',
        )
            ->setParameter('user', $userId, 'uuid')
            ->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    public function delete(SyncedPartySession $session): void
    {
        $entity = $this->entityManager
            ->getRepository(SyncedPartySessionEntity::class)
            ->find($session->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    public function purgeEnded(int $days, int $limit): int
    {
        // SQL because DQL has neither clock_timestamp() nor a limited DELETE. The foreign keys of
        // the party's own tables cascade. A party room keeps its parties' recaps while it exists,
        // so its parties stay. The table holds the running parties, the rooms' parties and those
        // that ended within the recap's 30 days, and the purge runs daily, so a scan serves it
        // without an index on ended_at.
        return (int) $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                DELETE FROM party_sessions
                WHERE id IN (
                    SELECT id FROM party_sessions
                    WHERE ended_at <= clock_timestamp() - make_interval(days => :days)
                      AND room_id IS NULL
                    ORDER BY ended_at, id
                    LIMIT :limit
                )
                SQL,
            ['days' => $days, 'limit' => $limit],
            ['days' => Types::INTEGER, 'limit' => Types::INTEGER],
        );
    }

    private function findEntityOrCreate(SyncedPartySession $session): SyncedPartySessionEntity
    {
        $existing = $this->entityManager
            ->getRepository(SyncedPartySessionEntity::class)
            ->find($session->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new SyncedPartySessionEntity(
            $session->getId(),
            $session->getPublicId(),
            $session->getKind()->value,
            $session->getHostUserId(),
            $session->getMaxMembers(),
            $session->getCreatedAt(),
            $session->getRoomId(),
        );
    }

    private function toDomain(SyncedPartySessionEntity $entity): SyncedPartySession
    {
        return SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            kind: PartyKind::from($entity->getKind()),
            hostUserId: $entity->getHostUserId(),
            maxMembers: $entity->getMaxMembers(),
            roomId: $entity->getRoomId(),
            controlShared: $entity->isControlShared(),
            waitForEveryone: $entity->waitsForEveryone(),
            currentItemId: $entity->getCurrentItemId(),
            playState: PlaybackState::from($entity->getPlayState()),
            anchorPosition: $entity->getAnchorPosition(),
            anchorAt: $entity->getAnchorAt(),
            revision: $entity->getRevision(),
            stateDeadlineKind: self::deadlineKind($entity->getStateDeadlineKind()),
            stateDeadlineAt: $entity->getStateDeadlineAt(),
            deadlineAt: $entity->getDeadlineAt(),
            endedAt: $entity->getEndedAt(),
            endedByAdministrator: $entity->isEndedByAdministrator(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        ));
    }

    private static function deadlineKind(?string $kind): ?DeadlineKind
    {
        return $kind === null ? null : DeadlineKind::from($kind);
    }

    private function syncToEntity(SyncedPartySession $session, SyncedPartySessionEntity $entity): void
    {
        $state = $session->getState();
        $entity->setHostUserId($state->hostUserId);
        $entity->setControlShared($state->controlShared);
        $entity->setWaitForEveryone($state->waitForEveryone);
        $entity->setCurrentItemId($state->currentItemId);
        $entity->setPlayState($state->playState->value);
        $entity->setAnchorPosition($state->anchorPosition);
        $entity->setAnchorAt($state->anchorAt);
        $entity->setRevision($state->revision);
        $entity->setStateDeadlineKind($state->stateDeadlineKind?->value);
        $entity->setStateDeadlineAt($state->stateDeadlineAt);
        $entity->setDeadlineAt($state->deadlineAt);
        $entity->setEndedAt($state->endedAt);
        $entity->setEndedByAdministrator($state->endedByAdministrator);
        // Every save records itself, also of an aggregate that did not change.
        $entity->setUpdatedAt(new \DateTimeImmutable());
    }
}
