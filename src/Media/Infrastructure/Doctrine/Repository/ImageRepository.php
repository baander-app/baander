<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Doctrine\Repository;

use App\Catalog\Application\Port\PersonPortraitAccessPortInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Media\Domain\Model\Image;
use App\Media\Domain\Model\ImageState;
use App\Media\Domain\ReadModel\ImageReadView;
use App\Media\Domain\Repository\ImageRepositoryInterface;
use App\Media\Infrastructure\Doctrine\Entity\ImageEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use LogicException;

final class ImageRepository implements ImageRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?PersonPortraitAccessPortInterface $personPortraits = null,
    ) {
    }

    public function findVisibleByPublicId(PublicId $publicId, MediaReadScope $scope): ?ImageReadView
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'i.id', 'i.publicId', 'i.path', 'i.extension', 'i.mimeType', 'i.blurhash',
                'i.size', 'i.width', 'i.height', 'i.imageableType', 'i.createdAt', 'i.updatedAt',
                'image_album.publicId AS albumPublicId', 'image_artist.publicId AS artistPublicId',
                'image_playlist.publicId AS playlistPublicId',
            )
            ->from(ImageEntity::class, 'i')
            ->leftJoin('i.album', 'image_album')
            ->leftJoin('i.artist', 'image_artist')
            ->leftJoin('i.playlist', 'image_playlist')
            ->where('i.publicId = :publicId')
            ->setParameter('publicId', $publicId);
        if ($scope->isUnrestricted()) {
            $qb->addSelect('1 AS albumVisible', '1 AS artistVisible', '1 AS playlistVisible');
        } else {
            if ($scope->getLibraries()->getLibraryIds() === []) {
                $qb->addSelect('0 AS albumVisible', '0 AS artistVisible');
            } else {
                $album = $this->albumVisibility('owner_album', 'owner_album.id = IDENTITY(i.album)');
                $artist = $this->artistVisibility('owner_artist');
                $qb->addSelect(
                    'CASE WHEN ' . $album . ' THEN 1 ELSE 0 END AS albumVisible',
                    'CASE WHEN ' . $artist . ' THEN 1 ELSE 0 END AS artistVisible',
                )->setParameter('image_libraries', $scope->getLibraries()->getLibraryIds(), ArrayParameterType::STRING);
            }
            if ($scope->getActorId() === null) {
                $qb->addSelect('0 AS playlistVisible');
            } else {
                $qb->addSelect(
                    'CASE WHEN ' . $this->playlistVisibility('owner_playlist') . ' THEN 1 ELSE 0 END AS playlistVisible',
                )->setParameter('image_actor', $scope->getActorId());
            }
        }

        $normalVisibility = clone $qb;
        $this->applyReadScope($normalVisibility, $scope);

        /** @var array{
         *     id: Uuid, publicId: PublicId, path: string, extension: string, mimeType: string,
         *     blurhash: ?string, size: int, width: int, height: int, imageableType: string,
         *     createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable,
         *     albumPublicId: PublicId|string|null, artistPublicId: PublicId|string|null, playlistPublicId: PublicId|string|null,
         *     albumVisible: int, artistVisible: int, playlistVisible: int
         * }|null $row
         */
        $row = $normalVisibility->getQuery()->getOneOrNullResult();
        if ($row === null && $scope->getActorId() !== null
            && $this->personPortraits?->canReadPortrait($publicId, $scope->getLibraries())) {
            $row = $qb->getQuery()->getOneOrNullResult();
        }
        if ($row === null) {
            return null;
        }

        return new ImageReadView(
            $row['id'],
            $row['publicId'],
            $row['path'],
            $row['extension'],
            $row['mimeType'],
            $row['blurhash'],
            $row['size'],
            $row['width'],
            $row['height'],
            $row['imageableType'],
            $this->visibleOwnerPublicId($row['albumPublicId'], (bool) $row['albumVisible']),
            $this->visibleOwnerPublicId($row['artistPublicId'], (bool) $row['artistVisible']),
            $this->visibleOwnerPublicId($row['playlistPublicId'], (bool) $row['playlistVisible']),
            $row['createdAt'],
            $row['updatedAt'],
        );
    }

    public function saveVisibleBlurhash(Uuid $imageId, string $blurhash, MediaReadScope $scope): bool
    {
        if ($this->entityManager->getUnitOfWork()->tryGetById(['id' => $imageId], ImageEntity::class) !== false) {
            throw new LogicException('Flush and clear the target image before an atomic blurhash update.');
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->update(ImageEntity::class, 'i')
            ->set('i.blurhash', ':blurhash')
            ->set('i.updatedAt', ':updatedAt')
            ->where('i.id = :id')
            ->setParameter('id', $imageId)
            ->setParameter('blurhash', $blurhash)
            ->setParameter('updatedAt', new DateTimeImmutable());
        $this->applyReadScope($qb, $scope);

        return $qb->getQuery()->execute() === 1;
    }

    private function applyReadScope(QueryBuilder $qb, MediaReadScope $scope): void
    {
        if ($scope->getActorId() === null) {
            $qb->andWhere('1 = 0');
            return;
        }
        if ($scope->isUnrestricted()) {
            return;
        }

        $predicates = [$this->playlistVisibility('visible_playlist')];
        $qb->setParameter('image_actor', $scope->getActorId());
        if ($scope->getLibraries()->getLibraryIds() !== []) {
            $predicates[] = $this->albumVisibility(
                'visible_album',
                'visible_album.id = IDENTITY(i.album) OR visible_album.coverImage = i.id',
            );
            $predicates[] = $this->artistVisibility('visible_artist', includeCover: true);
            $predicates[] = 'i.libraryId IN (:image_libraries)';
            $qb->setParameter('image_libraries', $scope->getLibraries()->getLibraryIds(), ArrayParameterType::STRING);
        }
        $qb->andWhere('(' . implode(' OR ', $predicates) . ')');
    }

    private function albumVisibility(string $alias, string $association): string
    {
        return <<<DQL
            EXISTS (
                SELECT $alias.id
                FROM App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity $alias
                WHERE ($association) AND IDENTITY($alias.library) IN (:image_libraries)
            )
            DQL;
    }

    private function artistVisibility(string $alias, bool $includeCover = false): string
    {
        // Start with visible relationships so PostgreSQL can use library and
        // association indexes instead of checking nested membership per artist.
        $albumArtist = $alias . '_album_artist';
        $songArtist = $alias . '_song_artist';
        $albumAssociation = "$albumArtist.id = IDENTITY(i.artist)";
        $songAssociation = "$songArtist.id = IDENTITY(i.artist)";
        if ($includeCover) {
            $albumAssociation .= " OR $albumArtist.coverImage = i.id";
            $songAssociation .= " OR $songArtist.coverImage = i.id";
        }

        return <<<DQL
            (
                EXISTS (
                    SELECT {$alias}_aa.id
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistAlbumEntity {$alias}_aa
                    JOIN {$alias}_aa.album {$alias}_album
                    JOIN {$alias}_aa.artist $albumArtist
                    WHERE IDENTITY({$alias}_album.library) IN (:image_libraries)
                        AND ($albumAssociation)
                ) OR EXISTS (
                    SELECT {$alias}_as.id
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity {$alias}_as
                    JOIN {$alias}_as.song {$alias}_song
                    JOIN {$alias}_song.album {$alias}_song_album
                    JOIN {$alias}_as.artist $songArtist
                    WHERE IDENTITY({$alias}_song_album.library) IN (:image_libraries)
                        AND ($songAssociation)
                )
            )
            DQL;
    }

    private function playlistVisibility(string $alias): string
    {
        return <<<DQL
            EXISTS (
                SELECT $alias.id
                FROM App\Playlist\Infrastructure\Doctrine\Entity\PlaylistEntity $alias
                WHERE $alias.id = IDENTITY(i.playlist) AND IDENTITY($alias.user) = :image_actor
            )
            DQL;
    }

    private function visibleOwnerPublicId(PublicId|string|null $ownerId, bool $visible): ?PublicId
    {
        if (!$visible || $ownerId === null) {
            return null;
        }

        return $ownerId instanceof PublicId ? $ownerId : PublicId::fromString($ownerId);
    }

    public function save(Image $image): void
    {
        $entity = $this->findEntityOrCreate($image);
        $this->syncToEntity($image, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function assignArtistOwner(Uuid $imageId, Uuid $artistId): bool
    {
        $assigned = (int) $this->entityManager
            ->createQuery(
                'UPDATE ' . ImageEntity::class . ' image SET image.artist = :artist, image.updatedAt = CURRENT_TIMESTAMP()'
                . " WHERE image.id = :image AND image.imageableType = 'artist' AND (image.artist IS NULL OR image.artist <> :artist)",
            )
            ->setParameter('artist', $artistId)
            ->setParameter('image', $imageId)
            ->execute();

        // The statement bypassed the unit of work: a loaded image would still name its old owner.
        $loaded = $this->entityManager->getUnitOfWork()->tryGetById(['id' => $imageId], ImageEntity::class);
        if ($assigned === 1 && $loaded !== false && !$this->entityManager->getUnitOfWork()->isUninitializedObject($loaded)) {
            $this->entityManager->refresh($loaded);
        }

        return $assigned === 1;
    }

    public function findByUuid(Uuid $uuid): ?Image
    {
        $entity = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUuids(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        $entities = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i')
            ->where('i.id IN (:ids)')
            ->setParameter('ids', $uuids)
            ->getQuery()
            ->getResult();

        $images = [];
        foreach ($entities as $entity) {
            $images[$entity->getId()->toString()] = $this->toDomain($entity);
        }

        return $images;
    }

    public function findByPublicId(PublicId $publicId): ?Image
    {
        $entity = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByOwner(string $imageableType, Uuid $ownerId): array
    {
        $qb = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i');

        $qb->where('i.imageableType = :type')
            ->setParameter('type', $imageableType);

        $this->addOwnerCondition($qb, $imageableType, $ownerId);
        $qb->orderBy('i.createdAt', 'ASC');

        $entities = $qb->getQuery()->getResult();

        return array_map(fn (ImageEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function findManagedVideoArtwork(Uuid $libraryId, string $pathPrefix): array
    {
        $prefix = addcslashes($pathPrefix, '%_\\') . '%';
        /** @var list<ImageEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(ImageEntity::class, 'i')
            ->where('i.imageableType = :type')
            ->andWhere('i.libraryId = :library')
            ->andWhere('i.path LIKE :prefix')
            ->setParameter('type', 'video')
            ->setParameter('library', $libraryId, 'uuid')
            ->setParameter('prefix', $prefix)
            ->orderBy('i.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    public function deleteSomeOfLibrary(Uuid $libraryId, int $most): array
    {
        /** @var list<array{id: Uuid, path: string}> $images */
        $images = $this->entityManager->createQueryBuilder()
            ->select('i.id, i.path')
            ->from(ImageEntity::class, 'i')
            ->where('i.libraryId = :library')
            ->setParameter('library', $libraryId, 'uuid')
            ->setMaxResults($most)
            ->getQuery()
            ->getArrayResult();
        $this->entityManager->createQuery('DELETE FROM ' . ImageEntity::class . ' i WHERE i.id IN (:ids)')
            ->execute(['ids' => array_column($images, 'id') |> (static fn (array $ids): array => array_map(strval(...), $ids))]);

        return array_column($images, 'path');
    }

    public function findPrimaryForOwner(string $imageableType, Uuid $ownerId): ?Image
    {
        $qb = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i');

        $qb->where('i.imageableType = :type')
            ->setParameter('type', $imageableType);

        $this->addOwnerCondition($qb, $imageableType, $ownerId);
        $qb->setMaxResults(1);

        $entity = $qb->getQuery()->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findAllAfter(?Uuid $cursor, int $limit): array
    {
        $qb = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i')
            ->orderBy('i.id', 'ASC')
            ->setMaxResults($limit);

        if ($cursor !== null) {
            $qb->where('i.id > :cursor')->setParameter('cursor', $cursor);
        }

        $entities = $qb->getQuery()->getResult();

        return array_map(fn (ImageEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function findAll(int $limit, int $offset): array
    {
        $entities = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i')
            ->orderBy('i.createdAt', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(fn (ImageEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function countAll(): int
    {
        return (int) $this->entityManager
            ->getRepository(ImageEntity::class)
            ->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function delete(Image $image): void
    {
        $entity = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->find($image->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    public function deleteByUuids(array $uuids): array
    {
        return $uuids === [] ? [] : $this->entityManager->getConnection()->transactional(function () use ($uuids): array {
            $ids = array_map(strval(...), $uuids);
            // In ID order, because two sessions can remove the same images.
            $images = $this->entityManager
                ->createQuery('SELECT i.id, i.path FROM ' . ImageEntity::class . ' i WHERE i.id IN (:ids) ORDER BY i.id')
                ->setParameter('ids', $ids)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getArrayResult();
            $this->entityManager->createQuery('DELETE FROM ' . ImageEntity::class . ' i WHERE i.id IN (:ids)')->execute(['ids' => $ids]);

            return array_column($images, 'path');
        });
    }

    // --- Internal ---

    private function findEntityOrCreate(Image $image): ImageEntity
    {
        $existing = $this->entityManager
            ->getRepository(ImageEntity::class)
            ->find($image->getId());

        if ($existing !== null) {
            return $existing;
        }

        $entity = new ImageEntity(
            $image->getPath(),
            $image->getExtension(),
            $image->getMimeType(),
            $image->getPublicId(),
            $image->getSize(),
            $image->getWidth(),
            $image->getHeight(),
            $image->getImageableType(),
            id: $image->getId(),
        );

        // Set owner relationships on new entity
        if ($image->getAlbumId() !== null) {
            $albumEntity = $this->entityManager->getRepository(AlbumEntity::class)->find($image->getAlbumId());
            if ($albumEntity !== null) {
                $entity->setAlbum($albumEntity);
            }
        }
        if ($image->getArtistId() !== null) {
            $artistEntity = $this->entityManager->getRepository(ArtistEntity::class)->find($image->getArtistId());
            if ($artistEntity !== null) {
                $entity->setArtist($artistEntity);
            }
        }

        return $entity;
    }

    private function toDomain(ImageEntity $entity): Image
    {
        return Image::reconstitute(new ImageState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            path: $entity->getPath(),
            extension: $entity->getExtension(),
            mimeType: $entity->getMimeType(),
            blurhash: $entity->getBlurhash(),
            size: $entity->getSize(),
            width: $entity->getWidth(),
            height: $entity->getHeight(),
            imageableType: $entity->getImageableType(),
            albumId: $entity->getAlbum()?->getId(),
            artistId: $entity->getArtist()?->getId(),
            playlistId: null, // playlist not mapped yet
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            libraryId: $entity->getLibraryId(),
        ));
    }

    private function syncToEntity(Image $image, ImageEntity $entity): void
    {
        $entity->setLibraryId($image->getLibraryId());
        $entity->setPath($image->getPath());
        $entity->setBlurhash($image->getBlurhash());
        $entity->setSize($image->getSize());
        $entity->setWidth($image->getWidth());
        $entity->setHeight($image->getHeight());

        // Sync owner relationships
        if ($image->getAlbumId() !== null) {
            $albumEntity = $this->entityManager->getRepository(AlbumEntity::class)->find($image->getAlbumId());
            $entity->setAlbum($albumEntity);
        } else {
            $entity->setAlbum(null);
        }
    }

    /**
     * @param QueryBuilder $qb
     */
    private function addOwnerCondition(QueryBuilder $qb, string $imageableType, Uuid $ownerId): void
    {
        match ($imageableType) {
            'album' => $qb->join('i.album', 'a')->andWhere('a.id = :ownerId'),
            'artist' => $qb->join('i.artist', 'ar')->andWhere('ar.id = :ownerId'),
            'playlist' => $qb->join('i.playlist', 'p')->andWhere('p.id = :ownerId'),
            'video' => $qb->andWhere('i.libraryId = :ownerId'),
            default => $qb->andWhere('1 = 0'),
        };

        $qb->setParameter('ownerId', $ownerId);
    }
}
