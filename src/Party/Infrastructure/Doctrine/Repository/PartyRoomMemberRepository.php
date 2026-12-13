<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Repository\PartyRoomMemberRepositoryInterface;
use App\Party\Infrastructure\Doctrine\Entity\PartyRoomMemberEntity;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class PartyRoomMemberRepository implements PartyRoomMemberRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function remember(Uuid $roomId, Uuid $userId, DateTimeImmutable $at): void
    {
        // SQL for ON CONFLICT DO NOTHING: turns on two parties of one room hold different party
        // locks, so both may remember the same person at once, and the second insert waits for the
        // first and then skips it instead of failing on the primary key. The room's owner, read in
        // the same statement, is never remembered.
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO party_room_members (room_id, user_id, remembered_at)
                SELECT id, :user, :at FROM party_rooms WHERE id = :room AND owner_user_id <> :user
                ON CONFLICT (room_id, user_id) DO NOTHING
                SQL,
            ['room' => $roomId->toString(), 'user' => $userId->toString(), 'at' => $at],
            ['at' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function forget(Uuid $roomId, Uuid $userId): bool
    {
        return $this->entityManager
            ->createQuery('DELETE FROM ' . PartyRoomMemberEntity::class . ' entry WHERE entry.roomId = :room AND entry.userId = :user')
            ->setParameter('room', $roomId, 'uuid')
            ->setParameter('user', $userId, 'uuid')
            ->execute() > 0;
    }

    public function remembers(Uuid $roomId, Uuid $userId): bool
    {
        // A query, not find(): the rows are written in SQL and DQL, past the identity map.
        return (int) $this->entityManager
            ->createQuery('SELECT COUNT(entry.roomId) FROM ' . PartyRoomMemberEntity::class . ' entry WHERE entry.roomId = :room AND entry.userId = :user')
            ->setParameter('room', $roomId, 'uuid')
            ->setParameter('user', $userId, 'uuid')
            ->getSingleScalarResult() > 0;
    }
}
