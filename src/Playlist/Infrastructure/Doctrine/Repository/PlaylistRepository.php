<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure\Doctrine\Repository;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Catalog\Application\Port\SongLookupInterface;
use App\Playlist\Application\Exception\PlaylistWriteConflictException;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Model\PlaylistPersistenceSnapshot;
use App\Playlist\Domain\Model\PlaylistSong;
use App\Playlist\Domain\ReadModel\PlaylistCollaborator;
use App\Playlist\Domain\ReadModel\PlaylistReadView;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Playlist\Infrastructure\Doctrine\Entity\PlaylistCollaboratorEntity;
use App\Playlist\Infrastructure\Doctrine\Entity\PlaylistEntity;
use App\Playlist\Infrastructure\Doctrine\Entity\PlaylistSongEntity;
use App\Playlist\Infrastructure\Doctrine\Query\PlaylistCoversReadQuery;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

final class PlaylistRepository implements PlaylistRepositoryInterface
{
    /**
     * Seed of hashtextextended(<owner id>, seed) for the lock that serializes an owner's playlist
     * creations. Its own seed keeps it apart from the application's other advisory locks; a hash
     * collision only makes unrelated work wait.
     */
    private const int OWNER_PLAYLISTS_LOCK_SEED = 20261125141000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SongLookupInterface $songs,
        private readonly TransactionPortInterface $transaction,
        private readonly PlaylistCoversReadQuery $covers,
    ) {
    }

    public function save(Playlist $playlist): void
    {
        if (!$playlist->hasCompleteSnapshot()) {
            throw new \LogicException('A metadata-only playlist cannot be saved. Load the complete playlist first.');
        }

        $write = function () use ($playlist): int {
            $isNew = $playlist->isNew();
            if (!$isNew) {
                $this->guardExistingWrite($playlist);
            }

            $entity = $this->findEntityOrCreate($playlist);
            $this->syncToEntity($playlist, $entity);
            $this->syncCollaboratorsToEntity($playlist, $entity, $isNew);
            $this->entityManager->persist($entity);
            $this->entityManager->flush();
            $this->writeSongs($playlist);

            return $entity->getPersistenceVersion();
        };
        try {
            $version = $this->transaction->run($write);
        } catch (TransactionDeadlockException $deadlock) {
            // With a writer that deletes songs, whose cascade locks the entries in another order.
            throw new PlaylistWriteConflictException($deadlock);
        }

        // An enclosing transaction still owns its final commit; after rollback callers reload.
        $playlist->markPersisted($version);
    }

    public function lockOwnerPlaylists(Uuid $ownerId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            // Outside a transaction the lock would end with its own statement and serialize nothing.
            throw new \LogicException('Lock an owner\'s playlists inside the transaction that creates the playlist.');
        }

        // SQL because DQL has no advisory lock. Not a row lock on the owner: sign-in takes
        // FOR NO KEY UPDATE on the user row, and a create must not queue behind it.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:owner, ' . self::OWNER_PLAYLISTS_LOCK_SEED . '))',
            ['owner' => $ownerId->toString()],
        )->free();
    }

    public function countOwnedBy(Uuid $ownerId): int
    {
        // A statement of its own after the lock: under READ COMMITTED it sees what the lock's
        // previous holder committed.
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(PlaylistEntity::class, 'p')
            ->where('IDENTITY(p.user) = :owner')
            ->setParameter('owner', $ownerId, 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findByUuid(Uuid $uuid): ?Playlist
    {
        $entity = $this->entityManager
            ->getRepository(PlaylistEntity::class)
            ->createQueryBuilder('p')
            ->where('p.id = :id')
            ->setParameter('id', $uuid, 'uuid')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity, $this->loadSongs($entity), $this->loadCollaboratorIds($entity)) : null;
    }

    public function findByPublicId(PublicId $publicId): ?Playlist
    {
        $entity = $this->entityManager
            ->getRepository(PlaylistEntity::class)
            ->createQueryBuilder('p')
            ->where('p.publicId = :publicId')
            ->setParameter('publicId', $publicId, 'public_id')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity, $this->loadSongs($entity), $this->loadCollaboratorIds($entity)) : null;
    }

    public function findByUser(Uuid $userId): array
    {
        // List projection — metadata only (no songs), since no save follows a list.
        $entities = $this->entityManager
            ->getRepository(PlaylistEntity::class)
            ->createQueryBuilder('p')
            ->innerJoin('p.user', 'u')
            ->where('u.id = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getResult();

        $collaborators = $this->loadCollaboratorIdsByPlaylist($entities);

        return array_map(
            fn(PlaylistEntity $entity) => $this->toDomain($entity, [], $collaborators[$entity->getId()->toString()] ?? [], complete: false),
            $entities,
        );
    }

    public function findReadByUser(Uuid $actorId, LibraryReadScope $scope, int $limit, int $offset): array
    {
        $query = $this->ownedOrShared($this->readProjection(), $actorId)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit);

        return $this->readViews($query, $scope);
    }

    public function countReadByUser(Uuid $actorId): int
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(PlaylistEntity::class, 'p');

        return (int) $this->ownedOrShared($query, $actorId)->getQuery()->getSingleScalarResult();
    }

    /** Narrows a query on playlists aliased p to those the actor owns or collaborates on. */
    private function ownedOrShared(QueryBuilder $query, Uuid $actorId): QueryBuilder
    {
        $collaborated = sprintf(
            'SELECT shared.id FROM %s c INNER JOIN c.playlist shared WHERE IDENTITY(c.user) = :actorId',
            PlaylistCollaboratorEntity::class,
        );

        return $query
            ->where(sprintf('IDENTITY(p.user) = :actorId OR p.id IN (%s)', $collaborated))
            ->setParameter('actorId', $actorId, 'uuid');
    }

    public function findRead(Uuid $playlistId, LibraryReadScope $scope): ?PlaylistReadView
    {
        $query = $this->readProjection()
            ->where('p.id = :playlistId')
            ->setParameter('playlistId', $playlistId, 'uuid');

        return $this->readViews($query, $scope)[0] ?? null;
    }

    /**
     * The list projection: metadata and the owner's public id, no songs, since no save follows a read.
     */
    private function readProjection(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(
                'p.id, p.publicId, owner.publicId AS ownerPublicId',
                'p.name, p.description, p.isPublic, p.isCollaborative, p.isSmart',
                'p.smartRules, p.createdAt, p.updatedAt',
            )
            ->from(PlaylistEntity::class, 'p')
            ->innerJoin('p.user', 'owner');
    }

    /**
     * Runs the projection and completes each row with its collaborators, and
     * with the number and the covers of the songs visible under the scope.
     *
     * @return list<PlaylistReadView>
     */
    private function readViews(QueryBuilder $query, LibraryReadScope $scope): array
    {
        if ($scope->isUnrestricted()) {
            $query->addSelect(sprintf(
                '(SELECT COUNT(membership.id) FROM %s membership WHERE membership.playlist = p.id) AS songCount',
                PlaylistSongEntity::class,
            ));
        }

        /**
         * @var list<array{
         *     id: Uuid, publicId: PublicId, ownerPublicId: PublicId, name: string,
         *     description: ?string, isPublic: bool, isCollaborative: bool, isSmart: bool,
         *     smartRules: array<array-key, mixed>, createdAt: \DateTimeImmutable,
         *     updatedAt: \DateTimeImmutable, songCount?: int|string
         * }> $rows
         */
        $rows = $query->getQuery()->getArrayResult();
        if ($rows === []) {
            return [];
        }

        $playlistIds = array_map(static fn (array $row): Uuid => $row['id'], $rows);
        $collaborators = $this->loadCollaboratorsByPlaylist($playlistIds);
        $covers = $this->covers->of($playlistIds, $scope);
        if (!$scope->isUnrestricted()) {
            $visibleCounts = $this->countVisibleSongsByPlaylist($playlistIds, $scope);
            foreach ($rows as $index => $row) {
                $rows[$index]['songCount'] = $visibleCounts[$row['id']->toString()] ?? 0;
            }
        }

        return array_map(static fn (array $row): PlaylistReadView => new PlaylistReadView(
            id: $row['id'],
            publicId: $row['publicId'],
            ownerPublicId: $row['ownerPublicId'],
            collaborators: $collaborators[$row['id']->toString()] ?? [],
            name: $row['name'],
            description: $row['description'],
            isPublic: $row['isPublic'],
            isCollaborative: $row['isCollaborative'],
            isSmart: $row['isSmart'],
            smartRules: $row['smartRules'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
            songCount: (int) $row['songCount'],
            covers: $covers[$row['id']->toString()] ?? [],
        ), $rows);
    }

    /**
     * The collaborators of each playlist, oldest row first.
     *
     * @param list<Uuid> $playlistIds
     * @return array<string, list<PlaylistCollaborator>> playlist UUID => collaborators; playlists without one are absent
     */
    private function loadCollaboratorsByPlaylist(array $playlistIds): array
    {
        /** @var list<array{playlistId: Uuid, publicId: PublicId, name: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('shared.id AS playlistId', 'collaborator.publicId', 'collaborator.name')
            ->from(PlaylistCollaboratorEntity::class, 'c')
            ->innerJoin('c.playlist', 'shared')
            ->innerJoin('c.user', 'collaborator')
            ->where('shared.id IN (:playlistIds)')
            ->setParameter('playlistIds', $playlistIds)
            ->orderBy('c.createdAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $byPlaylist = [];
        foreach ($rows as $row) {
            $byPlaylist[$row['playlistId']->toString()][] = new PlaylistCollaborator($row['publicId'], $row['name']);
        }

        return $byPlaylist;
    }

    /**
     * Counts each playlist's entries whose songs Catalog reports visible under the scope.
     *
     * @param list<Uuid> $playlistIds
     * @return array<string, int> playlist UUID => visible entry count; playlists without one are absent
     */
    private function countVisibleSongsByPlaylist(array $playlistIds, LibraryReadScope $scope): array
    {
        if ($scope->getLibraryIds() === []) {
            return [];
        }

        /** @var list<array{playlistId: string, songId: Uuid}> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(membership.playlist) AS playlistId', 'membership.songId')
            ->from(PlaylistSongEntity::class, 'membership')
            ->where('membership.playlist IN (:playlistIds)')
            ->setParameter('playlistIds', $playlistIds)
            ->getQuery()
            ->getArrayResult();
        if ($memberships === []) {
            return [];
        }

        $songIds = [];
        foreach ($memberships as $membership) {
            $songIds[$membership['songId']->toString()] = $membership['songId'];
        }
        $visible = [];
        foreach ($this->songs->visibleSongIds(array_values($songIds), $scope) as $songId) {
            $visible[$songId->toString()] = true;
        }

        $counts = [];
        foreach ($memberships as $membership) {
            if (isset($visible[$membership['songId']->toString()])) {
                $counts[$membership['playlistId']] = ($counts[$membership['playlistId']] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function findWithSongs(Uuid $id): ?Playlist
    {
        $entity = $this->entityManager
            ->getRepository(PlaylistEntity::class)
            ->find($id);

        return $entity !== null ? $this->toDomain($entity, $this->loadSongs($entity), $this->loadCollaboratorIds($entity)) : null;
    }

    public function findPlaylistNamesContainingSong(Uuid $songId): array
    {
        $playlistSongEntities = $this->entityManager
            ->getRepository(PlaylistSongEntity::class)
            ->createQueryBuilder('ps')
            ->innerJoin('ps.playlist', 'p')
            ->where('ps.songId = :songId')
            ->setParameter('songId', $songId, 'uuid')
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($playlistSongEntities as $psEntity) {
            $playlist = $psEntity->getPlaylist();
            $result[] = [
                'publicId' => $playlist->getPublicId()->toString(),
                'name' => $playlist->getName(),
            ];
        }

        return $result;
    }

    public function delete(Playlist $playlist): void
    {
        $this->transaction->run(function () use ($playlist): void {
            $id = $playlist->getId()->toString();
            $found = $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM playlists WHERE id = :id FOR UPDATE',
                ['id' => $id],
            );
            if ($found === false) {
                return;
            }

            $entity = $this->entityManager->find(PlaylistEntity::class, $playlist->getId());
            if ($entity === null) {
                throw new PlaylistWriteConflictException();
            }

            // The parent lock precedes the database's membership cascades, as it does in save.
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        });
    }

    // --- Internal ---

    private function guardExistingWrite(Playlist $playlist): void
    {
        $original = $playlist->getPersistenceSnapshot();
        if ($original === null) {
            throw new \LogicException('A persisted playlist needs its original complete snapshot.');
        }

        $connection = $this->entityManager->getConnection();
        $id = $playlist->getId()->toString();
        $updated = $connection->executeStatement(
            'UPDATE playlists SET persistence_version = persistence_version + 1 WHERE id = :id AND persistence_version = :version',
            ['id' => $id, 'version' => $original->version],
        );
        if ($updated !== 1) {
            throw new PlaylistWriteConflictException();
        }

        // Scalars bypass managed children that may still reflect an earlier query.
        // Lock the ORIGINAL memberships before scheduling any desired child changes.
        /** @var list<array{song_id: string, position: int|string}> $songRows */
        $songRows = $connection->fetchAllAssociative(
            'SELECT song_id, position FROM playlist_song WHERE playlist_id = :id ORDER BY position, song_id FOR UPDATE',
            ['id' => $id],
        );
        /** @var list<string> $collaboratorRows */
        $collaboratorRows = $connection->fetchFirstColumn(
            'SELECT user_id FROM playlist_collaborators WHERE playlist_id = :id ORDER BY user_id FOR UPDATE',
            ['id' => $id],
        );
        $positions = [];
        foreach ($songRows as $row) {
            $positions[$row['song_id']] = (int) $row['position'];
        }
        $current = PlaylistPersistenceSnapshot::fromMembership(
            $original->version,
            $positions,
            $collaboratorRows,
        );
        if (!$original->hasSameMembership($current)) {
            throw new PlaylistWriteConflictException();
        }
    }

    private function findEntityOrCreate(Playlist $playlist): PlaylistEntity
    {
        if (!$playlist->isNew()) {
            $existing = $this->entityManager->find(PlaylistEntity::class, $playlist->getId());
            if ($existing === null) {
                throw new PlaylistWriteConflictException();
            }
            // Refresh both the native CAS version and ORM original data before metadata writes.
            $this->entityManager->refresh($existing);

            return $existing;
        }

        $userEntity = $this->entityManager
            ->getRepository(UserEntity::class)
            ->find($playlist->getUserId());

        if ($userEntity === null) {
            throw new \RuntimeException(
                sprintf('User entity not found for UUID %s.', $playlist->getUserId()->toString()),
            );
        }

        return new PlaylistEntity(
            $playlist->getPublicId(),
            $userEntity,
            $playlist->getName(),
            id: $playlist->getId(),
        );
    }

    /**
     * @param PlaylistSong[] $songs
     * @param list<Uuid>     $collaboratorIds
     */
    private function toDomain(PlaylistEntity $entity, array $songs, array $collaboratorIds, bool $complete = true): Playlist
    {
        return Playlist::reconstitute(
            $entity->getId(),
            $entity->getPublicId(),
            $entity->getUser()->getId(),
            $entity->getName(),
            $entity->getDescription(),
            $entity->isPublic(),
            $entity->isCollaborative(),
            $entity->isSmart(),
            $entity->getSmartRules(),
            $entity->getCreatedAt(),
            $entity->getUpdatedAt(),
            $songs,
            $collaboratorIds,
            $entity->getPersistenceVersion(),
            $complete,
        );
    }

    /**
     * The playlist's collaborator user ids, oldest row first.
     *
     * @return list<Uuid>
     */
    private function loadCollaboratorIds(PlaylistEntity $entity): array
    {
        /** @var list<array{userId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(c.user) AS userId')
            ->from(PlaylistCollaboratorEntity::class, 'c')
            ->where('c.playlist = :playlist')
            ->setParameter('playlist', $entity)
            ->orderBy('c.createdAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): Uuid => Uuid::fromString($row['userId']), $rows);
    }

    /**
     * The collaborator user ids of every given playlist in one query, keyed by playlist id,
     * oldest row first within a playlist.
     *
     * @param list<PlaylistEntity> $entities
     *
     * @return array<string, list<Uuid>>
     */
    private function loadCollaboratorIdsByPlaylist(array $entities): array
    {
        if ($entities === []) {
            return [];
        }

        /** @var list<array{playlistId: string, userId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(c.playlist) AS playlistId', 'IDENTITY(c.user) AS userId')
            ->from(PlaylistCollaboratorEntity::class, 'c')
            ->where('c.playlist IN (:playlists)')
            ->setParameter('playlists', $entities)
            ->orderBy('c.createdAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $byPlaylist = [];
        foreach ($rows as $row) {
            $byPlaylist[$row['playlistId']][] = Uuid::fromString($row['userId']);
        }

        return $byPlaylist;
    }

    /**
     * Load the playlist's songs ordered by position.
     *
     * @return list<PlaylistSong>
     */
    private function loadSongs(PlaylistEntity $entity): array
    {
        /** @var list<array{song_id: string, position: int|string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT song_id, position FROM playlist_song WHERE playlist_id = :id ORDER BY position, song_id',
            ['id' => $entity->getId()->toString()],
        );

        return array_map(
            static fn (array $row): PlaylistSong => new PlaylistSong(Uuid::fromString($row['song_id']), (int) $row['position']),
            $rows,
        );
    }

    private function syncToEntity(Playlist $playlist, PlaylistEntity $entity): void
    {
        $entity->setName($playlist->getName());
        $entity->setDescription($playlist->getDescription());
        $entity->setPublic($playlist->isPublic());
        $entity->setCollaborative($playlist->isCollaborative());
        $entity->setSmart($playlist->isSmart());
        $entity->setSmartRules($playlist->getSmartRules());
    }

    /**
     * Writes the entries that differ from the snapshot, which guardExistingWrite() has compared with
     * the locked rows; a new playlist has neither. SQL, because one change can move thousands of
     * entries, and DQL has no upsert. fk_playlist_song_song_id rejects unknown songs.
     */
    private function writeSongs(Playlist $playlist): void
    {
        $stored = $playlist->getPersistenceSnapshot()->songPositions ?? [];
        $desired = [];
        foreach ($playlist->getSongs() as $song) {
            $desired[$song->getSongId()->toString()] = $song->getPosition();
        }
        $dropped = array_diff_key($stored, $desired);
        $written = array_diff_assoc($desired, $stored);

        $connection = $this->entityManager->getConnection();
        if ($dropped !== []) {
            $connection->executeStatement(
                'DELETE FROM playlist_song WHERE playlist_id = :playlist AND song_id = ANY(CAST(:songs AS uuid[]))',
                ['playlist' => $playlist->getId()->toString(), 'songs' => self::arrayLiteral(array_keys($dropped))],
            );
        }
        if ($written === []) {
            return;
        }
        try {
            // By song: the foreign keys take the songs in the order of the new rows, and a deletion of several takes
            // them in ID order.
            $connection->executeStatement(
                <<<'SQL'
                    INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at)
                    SELECT uuidv7(), :playlist, entry.song_id, entry.position, now(), now()
                    FROM unnest(CAST(:songs AS uuid[]), CAST(:positions AS integer[])) AS entry (song_id, position)
                    ORDER BY entry.song_id
                    ON CONFLICT (playlist_id, song_id) DO UPDATE SET position = EXCLUDED.position, updated_at = EXCLUDED.updated_at
                    SQL,
                [
                    'playlist' => $playlist->getId()->toString(),
                    'songs' => self::arrayLiteral(array_keys($written)),
                    'positions' => self::arrayLiteral($written),
                ],
            );
        } catch (ForeignKeyConstraintViolationException $violation) {
            // An added song is gone: reading again shows that, as after any other writer's change.
            throw str_contains($violation->getMessage(), 'fk_playlist_song_song_id')
                ? new PlaylistWriteConflictException($violation)
                : $violation;
        }
    }

    /**
     * A PostgreSQL array literal of values that need no quoting.
     *
     * @param array<array-key, string|int> $values
     */
    private static function arrayLiteral(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    /**
     * Reconcile persisted playlist_collaborators rows with the aggregate's collaborator ids:
     * a user the aggregate no longer names loses the row, a new one gets a row. This is the
     * only writer of that table. fk_playlist_collaborators_user_id rejects unknown users.
     */
    private function syncCollaboratorsToEntity(Playlist $playlist, PlaylistEntity $entity, bool $isNew): void
    {
        $desired = [];
        foreach ($playlist->collaboratorIds() as $userId) {
            $desired[$userId->toString()] = $userId;
        }

        // A playlist created in this save has no rows yet, so there is nothing to diff against.
        /** @var list<PlaylistCollaboratorEntity> $existing */
        $existing = $isNew ? [] : $this->entityManager
            ->getRepository(PlaylistCollaboratorEntity::class)
            ->createQueryBuilder('c')
            ->innerJoin('c.playlist', 'p')
            ->where('p.id = :playlistId')
            ->setParameter('playlistId', $playlist->getId())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $existingByUser = [];
        foreach ($existing as $row) {
            $existingByUser[$row->getUser()->getId()->toString()] = $row;
        }

        foreach ($existingByUser as $userIdStr => $row) {
            if (!array_key_exists($userIdStr, $desired)) {
                $this->entityManager->remove($row);
            }
        }

        foreach (array_diff_key($desired, $existingByUser) as $userId) {
            $user = $this->entityManager->getReference(UserEntity::class, $userId);
            $this->entityManager->persist(new PlaylistCollaboratorEntity($entity, $user));
        }
    }
}
