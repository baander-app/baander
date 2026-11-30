<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\MovieActivityWritePortInterface;
use App\Activity\Application\Port\MovieLovePortInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Activity\Infrastructure\Doctrine\Entity\MediaActivityEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MovieLove implements MovieLovePortInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private MediaActivityRepositoryInterface $activities,
        private MovieActivityWritePortInterface $writes,
    ) {
    }

    public function candidates(Uuid $member, int $offset, int $limit): array
    {
        $ids = $this->manager->createQueryBuilder()
            ->select('movie.publicId')
            ->from(MediaActivityEntity::class, 'activity')
            ->innerJoin('activity.movie', 'movie')
            ->where('activity.user = :member')
            ->andWhere('activity.love = TRUE')
            ->setParameter('member', $member, 'uuid')
            ->groupBy('movie.publicId')
            ->orderBy('MAX(activity.updatedAt)', 'DESC')
            ->addOrderBy('movie.publicId')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (PublicId|string $id): PublicId => PublicId::fromString((string) $id), $ids);
    }

    public function lovedMovieIds(Uuid $member, array $movies): array
    {
        if ($movies === []) {
            return [];
        }
        $ids = $this->manager->createQuery(
            'SELECT DISTINCT IDENTITY(activity.movie) FROM ' . MediaActivityEntity::class . ' activity
             WHERE activity.user = :member AND activity.movie IN (:movies) AND activity.love = TRUE',
        )
            ->setParameter('member', $member, 'uuid')
            ->setParameter('movies', array_map(static fn (Uuid $id): string => $id->toString(), $movies))
            ->getSingleColumnResult();

        return array_map(static fn (Uuid|string $id): string => (string) $id, $ids);
    }

    public function set(Uuid $member, Uuid $movie, bool $loved): void
    {
        $this->writes->run($member, $movie, function () use ($member, $movie, $loved): void {
            if ($loved && $this->lovedMovieIds($member, [$movie]) !== []) {
                return;
            }
            $changed = $this->manager->createQuery(
                'UPDATE ' . MediaActivityEntity::class . ' activity
                 SET activity.love = :loved, activity.updatedAt = :updated
                 WHERE activity.user = :member AND activity.movie = :movie AND activity.love <> :loved',
            )
                ->setParameter('loved', $loved)
                ->setParameter('updated', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
                ->setParameter('member', $member, 'uuid')
                ->setParameter('movie', $movie, 'uuid')
                ->execute();
            if ($changed === 0 && $loved) {
                $activity = MediaActivity::create($member, 'love', movieId: $movie);
                $activity->setLove(true);
                $this->activities->save($activity);
            }
        });
    }
}
