<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\DTO\SavedPlayQueue;
use App\Activity\Application\Port\SavedPlayQueueInterface;
use App\Shared\Domain\Model\Uuid;
use App\Activity\Infrastructure\Doctrine\Entity\SavedPlayQueueEntity;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(SavedPlayQueueInterface::class)]
final readonly class SavedPlayQueueStore implements SavedPlayQueueInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function find(Uuid $member): ?SavedPlayQueue
    {
        /** @var array{songIds: non-empty-list<string>, currentIndex: int, positionMs: int|string, client: string, savedAt: DateTimeImmutable}|null $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select('queue.songIds, queue.currentIndex, queue.positionMs, queue.client, queue.savedAt')
            ->from(SavedPlayQueueEntity::class, 'queue')
            ->where('queue.userId = :member')
            ->setParameter('member', $member, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $row === null ? null : new SavedPlayQueue(
            array_map(Uuid::fromString(...), $row['songIds']),
            $row['currentIndex'],
            (int) $row['positionMs'],
            $row['client'],
            $row['savedAt'],
        );
    }

    #[\Override]
    public function save(Uuid $member, SavedPlayQueue $queue): void
    {
        // SQL because ON CONFLICT has no DQL form: two clients of a member can save at the same time,
        // and the later one wins.
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO saved_play_queues (user_id, song_ids, current_index, position_ms, client, saved_at)
                VALUES (:member, :songs, :current, :position, :client, :at)
                ON CONFLICT (user_id) DO UPDATE
                SET song_ids = excluded.song_ids, current_index = excluded.current_index, position_ms = excluded.position_ms,
                    client = excluded.client, saved_at = excluded.saved_at
                SQL,
            [
                'member' => $member->toString(),
                'songs' => array_map(static fn (Uuid $song): string => $song->toString(), $queue->songs),
                'current' => $queue->current,
                'position' => $queue->position,
                'client' => $queue->client,
                'at' => $queue->savedAt,
            ],
            ['songs' => Types::JSON, 'current' => Types::INTEGER, 'position' => Types::BIGINT, 'at' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function clear(Uuid $member): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(SavedPlayQueueEntity::class, 'queue')
            ->where('queue.userId = :member')
            ->setParameter('member', $member, 'uuid')
            ->getQuery()
            ->execute();
    }
}
