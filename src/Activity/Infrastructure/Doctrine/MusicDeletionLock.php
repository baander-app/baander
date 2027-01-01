<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\MusicDeletionLockPortInterface;
use App\Activity\Application\Port\RatingKind;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class MusicDeletionLock implements MusicDeletionLockPortInterface
{
    public function __construct(
        private Connection $connection,
        private LoveStore $loves,
        private RatingStore $ratings,
    ) {
    }

    #[\Override]
    public function lock(array $albums, array $songs): void
    {
        $ids = static fn (array $items): array => array_map(static fn (Uuid $item): string => $item->toString(), $items);
        // SQL, so that no play is loaded.
        $this->connection->executeQuery(
            'SELECT activity.id FROM media_activities activity WHERE activity.album_id IN (:albums) OR activity.song_id IN (:songs) ORDER BY activity.id FOR UPDATE',
            ['albums' => $ids($albums), 'songs' => $ids($songs)],
            ['albums' => ArrayParameterType::STRING, 'songs' => ArrayParameterType::STRING],
        )->free();
        $this->loves->lock(LoveKind::Song, $songs);
        $this->loves->lock(LoveKind::Album, $albums);
        $this->ratings->lock(RatingKind::Song, $songs);
        $this->ratings->lock(RatingKind::Album, $albums);
    }
}
