<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\PodcastCoverStoreInterface;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastEpisodeEntity;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\PodcastShowEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(PodcastCoverStoreInterface::class)]
final readonly class PodcastCoverStore implements PodcastCoverStoreInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    #[\Override]
    public function findPicturesWithoutImage(Uuid $showId): array
    {
        // SQL because DQL cannot join tables without an association on more than an ID.
        return $this->entityManager->getConnection()->fetchAllKeyValue(
            <<<'SQL'
                SELECT episode.cover_hash, min(episode.path)
                FROM podcast_episodes episode
                JOIN library_file_index known ON known.library_id = episode.library_id AND known.path = episode.path AND known.available
                WHERE episode.show_id = :show AND episode.cover_hash IS NOT NULL AND episode.cover_image_id IS NULL
                GROUP BY episode.cover_hash
                SQL,
            ['show' => $showId->toString()],
        );
    }

    #[\Override]
    public function findImage(Uuid $showId, string $hash): ?Uuid
    {
        $parameters = ['show' => $showId->toString(), 'hash' => $hash];
        $image = $this->entityManager
            ->createQuery('SELECT e.coverImageId FROM ' . PodcastEpisodeEntity::class . ' e WHERE e.showId = :show AND e.coverHash = :hash AND e.coverImageId IS NOT NULL')
            ->setParameters($parameters)->setMaxResults(1)->getOneOrNullResult()
            ?? $this->entityManager
                ->createQuery('SELECT s.coverImageId FROM ' . PodcastShowEntity::class . ' s WHERE s.id = :show AND s.coverHash = :hash AND s.coverImageId IS NOT NULL')
                ->setParameters($parameters)->getOneOrNullResult();

        return $image['coverImageId'] ?? null;
    }

    #[\Override]
    public function showInEpisodes(Uuid $showId, string $hash, Uuid $imageId): int
    {
        return $this->entityManager
            ->createQuery(
                'UPDATE ' . PodcastEpisodeEntity::class . ' e SET e.coverImageId = :image, e.updatedAt = CURRENT_TIMESTAMP()'
                . ' WHERE e.showId = :show AND e.coverHash = :hash AND e.coverImageId IS NULL',
            )
            ->setParameters(['image' => $imageId->toString(), 'show' => $showId->toString(), 'hash' => $hash])
            ->execute();
    }

    #[\Override]
    public function findUnused(array $imageIds): array
    {
        // SQL because DQL cannot select from a list of values.
        $unused = $imageIds === [] ? [] : $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT DISTINCT former.id
                FROM jsonb_array_elements_text(CAST(:images AS jsonb)) AS former (id)
                WHERE NOT EXISTS (SELECT 1 FROM podcast_episodes episode WHERE episode.cover_image_id = CAST(former.id AS uuid))
                    AND NOT EXISTS (SELECT 1 FROM podcast_shows show WHERE show.cover_image_id = CAST(former.id AS uuid))
                SQL,
            ['images' => array_map(static fn (Uuid $id): string => $id->toString(), $imageIds)],
            ['images' => Types::JSON],
        );

        return array_map(Uuid::fromString(...), $unused);
    }
}
