<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\ArtistActivityMergePortInterface;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\RatingKind;
use App\Activity\Infrastructure\Doctrine\Entity\MediaActivityEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The activities this manager holds keep the source artist until read again; Catalog, which
 * deletes that artist, reads every loaded entity that holds it again after the delete.
 */
final readonly class ArtistActivityMerge implements ArtistActivityMergePortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoveStore $loves,
        private RatingStore $ratings,
    ) {
    }

    #[\Override]
    public function lock(array $artistIds): void
    {
        if ($artistIds === []) {
            return;
        }
        $this->lockPlays($artistIds);
        $this->loves->lock(LoveKind::Artist, $artistIds);
        $this->ratings->lock(RatingKind::Artist, $artistIds);
    }

    #[\Override]
    public function merge(Uuid $source, Uuid $target): void
    {
        if ($this->lockPlays([$source])) {
            // The activity's own updated time stays: nothing the listener did changed.
            $this->entityManager
                ->createQuery('UPDATE ' . MediaActivityEntity::class . ' activity SET activity.artist = :target WHERE activity.artist = :source')
                ->setParameter('source', $source)
                ->setParameter('target', $target)
                ->execute();
        }
        if ($this->loves->lock(LoveKind::Artist, [$source])) {
            $this->loves->move(LoveKind::Artist, $source, $target);
        }
        if ($this->ratings->lock(RatingKind::Artist, [$source])) {
            $this->ratings->move(RatingKind::Artist, $source, $target);
        }
    }

    /**
     * @param list<Uuid> $artistIds
     *
     * @return bool whether there are any
     */
    private function lockPlays(array $artistIds): bool
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT activity.id FROM media_activities activity WHERE activity.artist_id IN (:artists) ORDER BY activity.id FOR UPDATE',
            ['artists' => array_map(static fn (Uuid $artist): string => $artist->toString(), $artistIds)],
            ['artists' => ArrayParameterType::STRING],
        ) !== [];
    }
}
