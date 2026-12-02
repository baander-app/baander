<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoDiscTitleEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;

final readonly class DiscTitleBindingRepository implements DiscTitleBindingRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function findBoundByBackup(Uuid $discBackupId): array
    {
        $bound = [];
        $rows = $this->boundQuery()
            ->where('binding.discBackupId = :backup')
            ->setParameter('backup', $discBackupId, 'uuid')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $title = self::bound($row);
            $bound[$title->binding->title->key()] = $title;
        }

        return $bound;
    }

    public function findBoundByVideoIds(array $videoIds): array
    {
        if ($videoIds === []) {
            return [];
        }
        $bound = [];
        $rows = $this->boundQuery()
            ->where('binding.video IN (:videos)')
            ->setParameter('videos', array_map(static fn (Uuid $id): string => $id->toString(), $videoIds))
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $title = self::bound($row);
            $bound[$title->binding->videoId->toString()] = $title;
        }

        return $bound;
    }

    public function findBoundByTitle(Uuid $discBackupId, string $titleKey): ?BoundDiscTitle
    {
        $row = $this->boundQuery()
            ->where('binding.discBackupId = :backup')
            ->andWhere('binding.titleKey = :title')
            ->setParameter('backup', $discBackupId, 'uuid')
            ->setParameter('title', $titleKey)
            ->getQuery()
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        return is_array($row) ? self::bound($row) : null;
    }

    public function save(DiscTitleBinding $binding): void
    {
        $updated = $this->entityManager->createQueryBuilder()
            ->update(VideoDiscTitleEntity::class, 'binding')
            ->set('binding.sourceRevision', ':revision')
            ->where('binding.video = :video')
            ->andWhere('binding.discBackupId = :backup')
            ->andWhere('binding.titleKey = :title')
            ->setParameter('revision', $binding->sourceRevision)
            ->setParameter('video', $binding->videoId, 'uuid')
            ->setParameter('backup', $binding->discBackupId, 'uuid')
            ->setParameter('title', $binding->title->key())
            ->getQuery()
            ->execute();
        if ($updated === 1) {
            return;
        }

        $video = $this->entityManager->find(VideoEntity::class, $binding->videoId)
            ?? throw new InvalidArgumentException('A disc title binds an existing Video.');
        $entity = new VideoDiscTitleEntity($video, $binding->discBackupId, $binding->title->key(), $binding->sourceRevision);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->entityManager->detach($entity);
    }

    public function saveAll(array $bindings): void
    {
        if ($bindings === []) {
            return;
        }
        // The upsert updates only a row of the same backup and title, so RETURNING omits a Video bound elsewhere.
        $saved = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                INSERT INTO video_disc_titles (video_id, disc_backup_id, title_key, source_revision)
                SELECT * FROM unnest(CAST(:videos AS uuid[]), CAST(:backups AS uuid[]), CAST(:keys AS text[]), CAST(:revisions AS text[]))
                ON CONFLICT (video_id) DO UPDATE SET source_revision = EXCLUDED.source_revision
                WHERE video_disc_titles.disc_backup_id = EXCLUDED.disc_backup_id AND video_disc_titles.title_key = EXCLUDED.title_key
                RETURNING video_id
                SQL,
            [
                'videos' => self::arrayLiteral(array_map(static fn (DiscTitleBinding $binding): string => $binding->videoId->toString(), $bindings)),
                'backups' => self::arrayLiteral(array_map(static fn (DiscTitleBinding $binding): string => $binding->discBackupId->toString(), $bindings)),
                'keys' => self::arrayLiteral(array_map(static fn (DiscTitleBinding $binding): string => $binding->title->key(), $bindings)),
                'revisions' => self::arrayLiteral(array_map(static fn (DiscTitleBinding $binding): string => $binding->sourceRevision, $bindings)),
            ],
        );
        if (count($saved) !== count($bindings)) {
            throw new InvalidArgumentException('A disc title binding names a Video bound to another title.');
        }
    }

    /**
     * A PostgreSQL array literal of values that need no quoting: UUIDs, title keys and revision digests.
     *
     * @param list<string> $values
     */
    private static function arrayLiteral(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    private function boundQuery(): QueryBuilder
    {
        return $this->query()
            ->addSelect('video.publicId AS public_id', 'video.hash AS hash', 'video.path AS path', 'video.probe AS probe')
            ->join('binding.video', 'video');
    }

    private function query(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(binding.video) AS video_id', 'binding.discBackupId AS disc_backup_id', 'binding.titleKey AS title_key', 'binding.sourceRevision AS source_revision')
            ->from(VideoDiscTitleEntity::class, 'binding');
    }

    /** @param array<string, mixed> $row */
    private static function bound(array $row): BoundDiscTitle
    {
        return new BoundDiscTitle(
            self::binding($row),
            $row['public_id'] instanceof PublicId ? $row['public_id'] : PublicId::fromString((string) $row['public_id']),
            (string) $row['hash'],
            (string) $row['path'],
            is_array($row['probe']) ? $row['probe'] : [],
        );
    }

    /** @param array<string, mixed> $row */
    private static function binding(array $row): DiscTitleBinding
    {
        return new DiscTitleBinding(
            Uuid::fromString((string) $row['video_id']),
            $row['disc_backup_id'] instanceof Uuid ? $row['disc_backup_id'] : Uuid::fromString((string) $row['disc_backup_id']),
            DiscTitle::fromKey((string) $row['title_key']),
            (string) $row['source_revision'],
        );
    }
}
