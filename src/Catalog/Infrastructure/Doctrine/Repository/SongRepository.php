<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Application\Port\SongSortField;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Model\SongState;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Query\CatalogReadScopeQuery;
use App\Shared\Domain\Exception\CursorMismatchException;
use App\Shared\Domain\Model\CursorPage;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Doctrine\Repository\PgroongaSearchTrait;
use App\Shared\Infrastructure\Doctrine\Repository\RefreshedEntityTrait;
use App\Shared\Infrastructure\Doctrine\Type\InstantType;
use App\Shared\Infrastructure\Pagination\CursorCodec;
use App\Shared\Infrastructure\Pagination\CursorPaginator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

/**
 * Pure domain repository for songs.
 */
final class SongRepository implements SongRepositoryInterface
{
    use PerformerCreditsTrait;
    use PgroongaSearchTrait;
    use RefreshedEntityTrait;

    /** Keeps a path lookup's bound parameters far below PostgreSQL's limit per statement. */
    private const int PATHS_PER_STATEMENT = 1000;
    private const int IDS_PER_STATEMENT = 1000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CursorPaginator $cursorPaginator,
        private readonly CursorCodec $cursorCodec,
    ) {
    }

    public function findVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): ?Song
    {
        $entity = $this
            ->visibleQuery($scope)
            ->andWhere('visible.publicId = :publicId')
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
        return $entity === null ? null : $this->toDomain($entity);
    }

    public function findVisibleByUuid(Uuid $uuid, LibraryReadScope $scope): ?Song
    {
        $entity = $this
            ->visibleQuery($scope)
            ->andWhere('visible.id = :id')
            ->setParameter('id', $uuid)
            ->getQuery()
            ->getOneOrNullResult();
        return $entity === null ? null : $this->toDomain($entity);
    }

    public function countVisible(LibraryReadScope $scope): int
    {
        return (int) $this
            ->visibleQuery($scope)
            ->select('COUNT(visible.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function visibleQuery(LibraryReadScope $scope): QueryBuilder
    {
        $qb = $this->entityManager
            ->getRepository(SongEntity::class)
            ->createQueryBuilder('visible');
        CatalogReadScopeQuery::apply($qb, $scope, 'song', 'visible');
        return $qb;
    }

    public function getVisibleArtistNamesForSongs(array $songIds, LibraryReadScope $scope): array
    {
        if ($songIds === []) {
            return [];
        }
        $entities = $this
            ->visibleQuery($scope)
            ->andWhere('visible.id IN (:songIds)')
            ->setParameter('songIds', $songIds)
            ->getQuery()
            ->getResult();
        return $this->getArtistNamesForSongs(array_map(static fn (SongEntity $entity): Uuid => $entity->getId(), $entities));
    }

    public function getVisibleAlbumTitlesAndLanguagesByIds(array $albumIds, LibraryReadScope $scope): array
    {
        if ($albumIds === []) {
            return [];
        }
        $qb = $this->entityManager
            ->getRepository(AlbumEntity::class)
            ->createQueryBuilder('visible');
        CatalogReadScopeQuery::apply($qb, $scope, 'album', 'visible');
        $entities = $qb
            ->andWhere('visible.id IN (:albumIds)')
            ->setParameter('albumIds', $albumIds)
            ->getQuery()
            ->getResult();
        return $this->getAlbumTitlesAndLanguagesByIds(array_map(static fn (AlbumEntity $entity): Uuid => $entity->getId(), $entities));
    }

    public function save(Song $song): void
    {
        $entity = $this->findEntityOrCreate($song);
        $this->syncToEntity($song, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function persist(Song $song): void
    {
        $entity = $this->findEntityOrCreate($song);
        $this->syncToEntity($song, $entity);
        $this->entityManager->persist($entity);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    public function findByUuid(Uuid $uuid): ?Song
    {
        $entity = $this->entityManager
            ->getRepository(SongEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findFreshByUuid(Uuid $uuid): ?Song
    {
        $entity = $this->findRefreshedEntity($this->entityManager, SongEntity::class, $uuid);

        return $entity === null ? null : $this->toDomain($entity);
    }

    public function findByPublicId(PublicId $publicId): ?Song
    {
        $entity = $this->entityManager
            ->getRepository(SongEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function lockInIdOrder(array $songIds): void
    {
        // FOR UPDATE would also make the foreign keys of plays and credits wait, which lock the
        // row FOR KEY SHARE.
        $this->lockRows($songIds, 'FOR NO KEY UPDATE');
    }

    public function lockForRemoval(array $songIds): void
    {
        $this->lockRows($songIds, 'FOR UPDATE');
    }

    /**
     * @param list<Uuid>                       $songIds
     * @param 'FOR NO KEY UPDATE'|'FOR UPDATE' $strength
     */
    private function lockRows(array $songIds, string $strength): void
    {
        if ($songIds === []) {
            return;
        }

        // SQL, so that no song is loaded, and because DQL has no FOR NO KEY UPDATE. The rows are
        // locked in the order the sort returns them, so writers of the same songs never wait on
        // each other in a cycle.
        $this->entityManager->getConnection()->executeQuery(
            "SELECT id FROM songs WHERE id IN (:ids) ORDER BY id {$strength}",
            ['ids' => array_map(static fn (Uuid $id): string => $id->toString(), $songIds)],
            ['ids' => ArrayParameterType::STRING],
        )->free();
    }

    public function getLibraryIdByPublicId(PublicId $publicId): ?Uuid
    {
        try {
            $libraryId = $this->entityManager->createQuery(
                <<<'DQL'
                    SELECT IDENTITY(a.library)
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\SongEntity s
                    JOIN s.album a
                    WHERE s.publicId = :publicId
                    DQL,
            )
                ->setParameter('publicId', $publicId)
                ->getSingleScalarResult();

            return new Uuid((string) $libraryId);
        } catch (NoResultException|NonUniqueResultException) {
            return null;
        }
    }

    public function getLibraryIdsByPublicIds(array $publicIds): array
    {
        $values = array_map(static fn (PublicId $id): string => $id->toString(), $publicIds) |> array_unique(...) |> array_values(...);
        $libraries = [];
        foreach (array_chunk($values, self::IDS_PER_STATEMENT) as $chunk) {
            /** @var list<array{publicId: PublicId, library: string}> $rows */
            $rows = $this->entityManager->createQuery(
                <<<'DQL'
                    SELECT s.publicId AS publicId, IDENTITY(a.library) AS library
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\SongEntity s
                    JOIN s.album a
                    WHERE s.publicId IN (:publicIds)
                    DQL,
            )
                ->setParameter('publicIds', $chunk, ArrayParameterType::STRING)
                ->getResult();
            foreach ($rows as $row) {
                $libraries[$row['publicId']->toString()] = new Uuid($row['library']);
            }
        }

        return $libraries;
    }

    public function findByPathsInLibrary(Uuid $libraryId, array $paths): array
    {
        $songs = [];
        foreach (array_chunk($paths |> array_unique(...) |> array_values(...), self::PATHS_PER_STATEMENT) as $chunk) {
            /** @var list<SongEntity> $entities */
            $entities = $this->entityManager->createQuery(
                <<<'DQL'
                    SELECT s, a
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\SongEntity s
                    JOIN s.album a
                    WHERE a.library = :libraryId AND s.path IN (:paths)
                    ORDER BY s.createdAt ASC, s.id ASC
                    DQL,
            )
                ->setParameter('libraryId', $libraryId, 'uuid')
                ->setParameter('paths', $chunk)
                ->getResult();
            foreach ($entities as $entity) {
                $songs[$entity->getPath()] ??= $this->toDomain($entity);
            }
        }

        return $songs;
    }

    public function findByHash(string $hash): ?Song
    {
        $entity = $this->entityManager
            ->getRepository(SongEntity::class)
            ->findOneBy(['hash' => $hash]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUuids(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        $entities = $this->entityManager
            ->getRepository(SongEntity::class)
            ->findBy(['id' => $uuids]);

        $result = [];
        foreach ($entities as $entity) {
            $song = $this->toDomain($entity);
            $result[$song->getId()->toString()] = $song;
        }

        return $result;
    }

    public function findVisibleByUuids(array $uuids, LibraryReadScope $scope): array
    {
        $result = [];
        foreach ($this->findVisibleIn('id', $uuids, $scope) as $song) {
            $result[$song->getId()->toString()] = $song;
        }

        return $result;
    }

    public function findVisibleByPublicIds(array $publicIds, LibraryReadScope $scope): array
    {
        $result = [];
        foreach ($this->findVisibleIn('publicId', $publicIds, $scope) as $song) {
            $result[$song->getPublicId()->toString()] = $song;
        }

        return $result;
    }

    public function lockForMark(Uuid $id): bool
    {
        $connection = $this->entityManager->getConnection();
        // A row lock taken outside a transaction ends with its own statement.
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Lock a song for a member\'s mark inside the transaction that stores the mark.');
        }

        // SQL, so the row is locked without loading the song.
        return $connection->fetchOne('SELECT 1 FROM songs WHERE id = :id FOR SHARE', ['id' => $id->toString()]) !== false;
    }

    /**
     * The songs the scope can read among those whose $field is one of $values.
     *
     * @param 'id'|'publicId'     $field
     * @param list<Uuid|PublicId> $values
     *
     * @return list<Song>
     */
    private function findVisibleIn(string $field, array $values, LibraryReadScope $scope): array
    {
        if ($values === []) {
            return [];
        }

        /**
         * @var list<array{
         *     id: Uuid,
         *     publicId: PublicId,
         *     title: string,
         *     path: string,
         *     size: int,
         *     mimeType: string,
         *     length: ?float,
         *     lyrics: ?string,
         *     track: ?int,
         *     disc: ?int,
         *     year: ?int,
         *     comment: ?string,
         *     hash: ?string,
         *     bitrate: ?int,
         *     sampleRate: ?int,
         *     channels: ?int,
         *     codec: ?string,
         *     containerFormat: ?string,
         *     streamIndex: ?int,
         *     explicit: bool,
         *     energy: ?float,
         *     danceability: ?float,
         *     valence: ?float,
         *     acousticness: ?float,
         *     instrumentalness: ?float,
         *     liveness: ?float,
         *     spechiness: ?float,
         *     loudness: ?float,
         *     mbid: ?string,
         *     discogsId: ?string,
         *     spotifyId: ?string,
         *     lockedFields: list<string>,
         *     matchedFields: list<string>,
         *     matchCheckedAt: ?\DateTimeImmutable,
         *     lyricsFromFile: bool,
         *     createdAt: \DateTimeImmutable,
         *     updatedAt: \DateTimeImmutable,
         *     album: array{id: Uuid, publicId: PublicId}
         * }> $rows
         */
        $rows = $this->visibleQuery($scope)
            ->addSelect('read_album')
            ->innerJoin('visible.album', 'read_album')
            ->andWhere("visible.{$field} IN (:ids)")
            ->setParameter('ids', array_map(static fn (Uuid|PublicId $value): string => $value->toString(), $values), ArrayParameterType::STRING)
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = Song::reconstitute(new SongState(
                id: $row['id'],
                publicId: $row['publicId'],
                album: $row['album']['id'],
                title: $row['title'],
                path: $row['path'],
                size: $row['size'],
                mimeType: $row['mimeType'],
                length: $row['length'],
                lyrics: $row['lyrics'],
                track: $row['track'],
                disc: $row['disc'],
                year: $row['year'],
                comment: $row['comment'],
                hash: $row['hash'],
                bitrate: $row['bitrate'],
                sampleRate: $row['sampleRate'],
                channels: $row['channels'],
                codec: $row['codec'],
                explicit: $row['explicit'],
                energy: $row['energy'],
                danceability: $row['danceability'],
                valence: $row['valence'],
                acousticness: $row['acousticness'],
                instrumentalness: $row['instrumentalness'],
                liveness: $row['liveness'],
                spechiness: $row['spechiness'],
                loudness: $row['loudness'],
                mbid: $row['mbid'],
                discogsId: $row['discogsId'],
                spotifyId: $row['spotifyId'],
                lockedFields: $row['lockedFields'],
                albumPublicId: $row['album']['publicId'],
                createdAt: $row['createdAt'],
                updatedAt: $row['updatedAt'],
                containerFormat: $row['containerFormat'],
                streamIndex: $row['streamIndex'],
                matchedFields: $row['matchedFields'],
                matchCheckedAt: $row['matchCheckedAt'],
                lyricsFromFile: $row['lyricsFromFile'],
            ));
        }

        return $result;
    }

    /**
     * @return Song[]
     */
    public function findByAlbum(Uuid $albumId, int $limit = 100): array
    {
        $entities = $this->entityManager
            ->getRepository(SongEntity::class)
            ->findBy(
                ['album' => $albumId],
                ['id' => 'ASC'],
                $limit,
            );

        return array_map(fn (SongEntity $entity) => $this->toDomain($entity), $entities);
    }

    /**
     * @return Song[]
     */
    public function findByAlbumSortedByTrack(Uuid $albumId): array
    {
        $entities = $this->entityManager
            ->getRepository(SongEntity::class)
            ->findBy(
                ['album' => $albumId],
                ['disc' => 'ASC', 'track' => 'ASC'],
            );

        return array_map(fn (SongEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function findIdsByAlbums(array $albumIds): array
    {
        if ($albumIds === []) {
            return [];
        }

        /** @var list<Uuid|string> $ids */
        $ids = $this->entityManager
            ->createQuery('SELECT song.id FROM ' . SongEntity::class . ' song WHERE song.album IN (:albums) ORDER BY song.id')
            ->setParameter('albums', array_map(static fn (Uuid $id): string => $id->toString(), $albumIds))
            ->getSingleColumnResult();

        return array_map(static fn (Uuid|string $id): Uuid => $id instanceof Uuid ? $id : Uuid::fromString($id), $ids);
    }

    public function findFreshByUuids(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        /** @var list<SongEntity> $entities */
        $entities = $this->entityManager
            ->createQuery('SELECT song FROM ' . SongEntity::class . ' song WHERE song.id IN (:ids) ORDER BY song.id')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toString(), $uuids))
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $songs = [];
        foreach ($entities as $entity) {
            $songs[$entity->getId()->toString()] = $this->toDomain($entity);
        }

        return $songs;
    }

    public function search(SearchOptions $options): SearchResult
    {
        return $this->searchVisible($options, LibraryReadScope::unrestricted());
    }

    public function searchVisible(SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        if (!$options->hasQuery()) {
            return SearchResult::empty();
        }

        $predicate = CatalogReadScopeQuery::native($scope, 'song', $options);
        $result = $this->buildScopedScoredQuery(
            $options,
            $this->entityManager,
            SongEntity::class,
            'songs',
            'title',
            $predicate['predicate'],
            $predicate['parameters'],
            $predicate['types'],
        );

        $songs = array_map(
            fn (SongEntity $entity) => self::entityToDomain($entity),
            $result['entities'],
        );

        return SearchResult::create($songs, $result['total'], $result['highestScore']);
    }

    public function searchWithCursor(SearchOptions $options): CursorPage
    {
        return $this->searchVisibleWithCursor($options, LibraryReadScope::unrestricted());
    }

    public function searchVisibleWithCursor(SearchOptions $options, LibraryReadScope $scope): CursorPage
    {
        $qb = $this->entityManager
            ->getRepository(SongEntity::class)
            ->createQueryBuilder('s');

        CatalogReadScopeQuery::apply($qb, $scope, 'song', 's');

        $applyFilters = function (QueryBuilder $qb, array $filters): void {
            foreach ($filters as $filter) {
                match ($filter['field']) {
                    'genres' => $this->applyGenreFilter($qb, $filter['operator'], $filter['value']),
                    'artistId' => $this->applyArtistIdFilter($qb, $filter['value']),
                    'albumId' => $this->applyAlbumIdFilter($qb, $filter['value']),
                    'publicIds' => $this->applyPublicIdsFilter($qb, $filter['value']),
                    default => null,
                };
            }
        };

        $qb = $this->buildFilterQuery($options, $qb, 's.title', $applyFilters);

        $sortField = $options->hasSort() ? SongSortField::from($options->getSortField()) : SongSortField::Title;
        $descending = $options->hasSort() && strtolower($options->getSortOrder()) === 'desc';

        if ($options->getCursor() !== null) {
            $cursorId = $options->getCursor()->getValues()['id'] ?? null;
            try {
                if (!is_string($cursorId)) {
                    throw new \InvalidArgumentException('Missing cursor public identity.');
                }
                PublicId::fromString($cursorId);
            } catch (\InvalidArgumentException $exception) {
                throw new CursorMismatchException('Invalid cursor public identity.', previous: $exception);
            }
        }

        $result = $this->cursorPaginator->paginate(
            $qb,
            $this->resolveSortColumn($sortField, $qb),
            's.publicId',
            $options->getCursor(),
            $options->getLimit(),
            $this->buildValueExtractor($sortField),
            descending: $descending,
            // Albums without a year sort before every year.
            nullableSort: $sortField === SongSortField::Year,
            // A cursor keeps its position only in the ordering that issued it.
            cursorBinding: $sortField->value . ':' . ($descending ? 'desc' : 'asc'),
        );

        $domainItems = array_map(fn(SongEntity $e) => self::entityToDomain($e), $result->items);

        return new CursorPage(
            items: $domainItems,
            nextCursor: $result->nextCursor !== null ? $this->cursorCodec->encode($result->nextCursor) : null,
            prevCursor: $result->prevCursor !== null ? $this->cursorCodec->encode($result->prevCursor) : null,
            hasNextPage: $result->hasNextPage,
            hasPreviousPage: $result->hasPreviousPage,
            total: $result->total,
            staleCursor: $result->staleCursor,
            perPage: $result->perPage,
        );
    }

    public function count(): int
    {
        return (int) $this->entityManager
            ->getRepository(SongEntity::class)
            ->count([]);
    }

    public function countByAlbum(Uuid $albumId): int
    {
        return (int) $this->entityManager
            ->getRepository(SongEntity::class)
            ->count(['album' => $albumId]);
    }

    public function delete(Song $song): void
    {
        $entity = $this->entityManager
            ->getRepository(SongEntity::class)
            ->find($song->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    public function addArtistCredit(Uuid $songId, Uuid $artistId, string $role, string $creditedName): void
    {
        // Both are usually managed already: the song persisted by the caller, the artist resolved
        // by the import, so neither lookup queries the database.
        $songEntity = $this->entityManager->find(SongEntity::class, $songId)
            ?? throw new \RuntimeException(sprintf('Song not found: %s', $songId->toString()));
        $artistEntity = $this->entityManager->find(ArtistEntity::class, $artistId)
            ?? throw new \RuntimeException(sprintf('Artist not found: %s', $artistId->toString()));

        $this->entityManager->persist(new ArtistSongEntity($artistEntity, $songEntity, $role, $creditedName));
    }

    public function removeArtistCredits(Uuid $songId): void
    {
        // A statement, not entity removal: the unit of work runs its inserts before its deletes, so
        // a removed credit and a new one with the same artist and role, flushed together, would
        // break uniq_artist_song_artist_id_song_id_role.
        $this->entityManager->createQueryBuilder()
            ->delete(ArtistSongEntity::class, 'credit')
            ->where('credit.song = :songId')
            ->setParameter('songId', $songId, 'uuid')
            ->getQuery()
            ->execute();
    }

    public function replacePerformerCredits(Uuid $songId, array $credits): bool
    {
        return $this->writePerformerCredits(ArtistSongEntity::class, 'song', $songId, $credits);
    }

    public function findCreditedSongIds(array $songIds): array
    {
        if ($songIds === []) {
            return [];
        }

        $rows = $this->entityManager->createQuery(
            <<<'DQL'
                SELECT DISTINCT s.id AS songId
                FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity ass
                JOIN ass.song s
                WHERE s.id IN (:songIds)
                DQL,
        )
            ->setParameter('songIds', $songIds)
            ->getResult();

        return array_map(static fn (array $row): string => $row['songId']->toString(), $rows);
    }

    /**
     * The name the song shows: the credited name of its primary credit, not the
     * artist's own name. Among several primary credits, the first by credited
     * name, then artist ID.
     */
    public function getArtistNameForSong(Uuid $songId): ?string
    {
        $result = $this->entityManager->createQuery(
            <<<'DQL'
                SELECT ass.creditedName AS name
                FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity ass
                JOIN ass.artist a
                JOIN ass.song s
                WHERE s.id = :songId AND ass.role = 'primary'
                ORDER BY ass.creditedName ASC, a.id ASC
                DQL,
        )
            ->setParameter('songId', $songId)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $result['name'] ?? null;
    }

    public function getArtistNamesForSongs(array $songIds): array
    {
        if ($songIds === []) {
            return [];
        }

        $results = $this->entityManager->createQuery(
            <<<'DQL'
                SELECT s.id AS songId, ass.creditedName AS artistName
                FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity ass
                JOIN ass.artist a
                JOIN ass.song s
                WHERE s.id IN (:songIds) AND ass.role = 'primary'
                ORDER BY ass.creditedName ASC, a.id ASC
                DQL,
        )
            ->setParameter('songIds', $songIds)
            ->getResult();

        // Same choice as getArtistNameForSong when a song has several primary credits.
        $map = [];
        foreach ($results as $row) {
            $map[$row['songId']->toString()] ??= $row['artistName'];
        }

        return $map;
    }

    public function getGenreNamesForSongs(array $songIds): array
    {
        if ($songIds === []) {
            return [];
        }

        $results = $this->entityManager->createQuery(
            <<<'DQL'
                SELECT IDENTITY(gs.song) AS songId, g.name
                FROM App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity gs
                JOIN gs.genre g
                WHERE gs.song IN (:songIds)
                DQL,
        )
            ->setParameter('songIds', $songIds)
            ->getResult();

        $map = [];
        foreach ($results as $row) {
            $songId = $row['songId'];
            $map[$songId][] = $row['name'];
        }

        return $map;
    }

    public function getAlbumTitlesAndLanguagesByIds(array $albumIds): array
    {
        if ($albumIds === []) {
            return [];
        }

        $results = $this->entityManager->createQuery(
            <<<'DQL'
                SELECT a.id AS albumId, a.title, a.language
                FROM App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity a
                WHERE a.id IN (:albumIds)
                DQL,
        )
            ->setParameter('albumIds', $albumIds)
            ->getResult();

        $map = [];
        foreach ($results as $row) {
            $map[$row['albumId']->toString()] = ['title' => $row['title'], 'language' => $row['language']];
        }

        return $map;
    }
    public function findAllForRecommendations(): array
    {
        $entities = $this->entityManager
            ->getRepository(SongEntity::class)
            ->createQueryBuilder('s')
            ->leftJoin('s.album', 'a')
            ->leftJoin('s.genres', 'gs')
            ->getQuery()
            ->getResult();

        return array_map(fn (SongEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function findUpdatedAfter(\DateTimeImmutable $since): array
    {
        $entities = $this->entityManager
            ->getRepository(SongEntity::class)
            ->createQueryBuilder('s')
            ->where('s.updatedAt > :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getResult();

        return array_map(fn (SongEntity $entity) => $this->toDomain($entity), $entities);
    }

    // --- Internal ---

    private function applyArtistIdFilter(QueryBuilder $qb, string $artistPublicId): void
    {
        $artistEntity = $this->entityManager
            ->getRepository(ArtistEntity::class)
            ->findOneBy(['publicId' => PublicId::fromString($artistPublicId)]);

        if ($artistEntity === null) {
            $qb->andWhere('1 = 0');
            return;
        }

        $qb->andWhere($qb->expr()->in(
            's.id',
            'SELECT IDENTITY(ass_filter.song) FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity ass_filter ' .
            'WHERE ass_filter.artist = :artist_filter_id',
        ))->setParameter('artist_filter_id', $artistEntity->getId());
    }

    private function applyAlbumIdFilter(QueryBuilder $qb, string $albumPublicId): void
    {
        $albumEntity = $this->entityManager
            ->getRepository(AlbumEntity::class)
            ->findOneBy(['publicId' => PublicId::fromString($albumPublicId)]);

        if ($albumEntity === null) {
            $qb->andWhere('1 = 0');
            return;
        }

        $qb->andWhere('s.album = :album_filter_id')
            ->setParameter('album_filter_id', $albumEntity->getId());
    }

    private function resolveSortColumn(SongSortField $sortField, QueryBuilder $qb): string
    {
        return match ($sortField) {
            SongSortField::Title => 's.title',
            SongSortField::Artist => $this->joinArtistForSort($qb),
            SongSortField::Album => $this->joinAlbumForSort($qb),
            SongSortField::Year => $this->joinAlbumYearForSort($qb),
            SongSortField::Added => 's.createdAt',
        };
    }

    /**
     * Sorts by the name the song list displays: the credited name of the first
     * primary credit by (credited name, artist ID), as getArtistNameForSong
     * returns it, or '' for a song without one. The key must equal the cursor
     * value from buildValueExtractor, and it must be a plain row expression:
     * the keyset condition is a WHERE clause, so an aggregate with GROUP BY
     * cannot be used.
     */
    private function joinArtistForSort(QueryBuilder $qb): string
    {
        $qb->leftJoin(ArtistSongEntity::class, 'ass_sort', 'WITH', "ass_sort.song = s.id AND ass_sort.role = 'primary'")
            ->leftJoin(ArtistEntity::class, 'ar_sort', 'WITH', 'ar_sort.id = ass_sort.artist')
            // Keep one joined row per song: the first primary credit by (credited name, artist ID).
            ->andWhere(<<<'DQL'
                ar_sort.id IS NULL OR NOT EXISTS (
                    SELECT ass_first.id
                    FROM App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity ass_first
                    JOIN ass_first.artist ar_first
                    WHERE ass_first.song = s.id AND ass_first.role = 'primary'
                        AND (ass_first.creditedName < ass_sort.creditedName
                            OR (ass_first.creditedName = ass_sort.creditedName AND ar_first.id < ar_sort.id))
                )
                DQL);

        // CASE rather than COALESCE: DQL accepts CASE in ORDER BY.
        return "CASE WHEN ar_sort.id IS NULL THEN '' ELSE ass_sort.creditedName END";
    }

    private function joinAlbumForSort(QueryBuilder $qb): string
    {
        $qb->leftJoin(AlbumEntity::class, 'al_sort', 'WITH', 'al_sort.id = s.album');
        return 'al_sort.title';
    }

    private function buildValueExtractor(SongSortField $sortField): \Closure
    {
        return match ($sortField) {
            SongSortField::Artist => function (SongEntity $e): array {
                $artistName = $this->getArtistNameForSong($e->getId()) ?? '';
                return ['sort' => $artistName, 'id' => $e->getPublicId()->toString()];
            },
            SongSortField::Album => fn (SongEntity $e): array => ['sort' => $e->getAlbum()->getTitle(), 'id' => $e->getPublicId()->toString()],
            SongSortField::Year => fn (SongEntity $e): array => ['sort' => $e->getAlbum()->getYear(), 'id' => $e->getPublicId()->toString()],
            // Keep the microseconds: a whole-second cursor sorts before its own row and repeats or skips songs added within that second.
            SongSortField::Added => fn (SongEntity $e): array => ['sort' => $e->getCreatedAt()->format(InstantType::WRITE_FORMAT), 'id' => $e->getPublicId()->toString()],
            SongSortField::Title => fn (SongEntity $e): array => ['sort' => $e->getTitle(), 'id' => $e->getPublicId()->toString()],
        };
    }

    private function joinAlbumYearForSort(QueryBuilder $qb): string
    {
        $qb->leftJoin(AlbumEntity::class, 'al_y_sort', 'WITH', 'al_y_sort.id = s.album');
        return 'al_y_sort.year';
    }

    private function applyGenreFilter(QueryBuilder $qb, string $operator, mixed $value): void
    {
        if (!is_string($value) || $value === '') {
            return;
        }

        $isExclusion = str_starts_with($value, '!');
        $genreSlugs = $isExclusion ? substr($value, 1) : $value;

        if ($genreSlugs === '') {
            return;
        }

        $slugs = array_map('trim', explode(',', $genreSlugs)) |> array_filter(...);
        if ($slugs === []) {
            return;
        }

        if ($isExclusion) {
            // Subquery to avoid count inflation in cursor pagination
            $notInGenres = $qb->expr()->notIn(
                's.id',
                sprintf(
                    'SELECT IDENTITY(gs.song) FROM App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity gs JOIN gs.genre g WHERE g.slug IN (:excluded_genres)',
                ),
            );
            $qb->andWhere($notInGenres)->setParameter('excluded_genres', $slugs);
        } else {
            $inGenres = $qb->expr()->in(
                's.id',
                sprintf(
                    'SELECT IDENTITY(gs.song) FROM App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity gs JOIN gs.genre g WHERE g.slug IN (:included_genres)',
                ),
            );
            $qb->andWhere($inGenres)->setParameter('included_genres', $slugs);
        }
    }

    private function applyPublicIdsFilter(QueryBuilder $qb, string $publicIds): void
    {
        if ($publicIds === '') {
            return;
        }

        $ids = array_map('trim', explode(',', $publicIds)) |> array_filter(...);
        if ($ids === []) {
            return;
        }

        $publicIdObjects = array_map(fn(string $id) => PublicId::fromString($id), $ids);

        $qb->andWhere($qb->expr()->in('s.publicId', ':public_ids_filter'))
            ->setParameter('public_ids_filter', $publicIdObjects);
    }

    /**
     * Convert a SongEntity to a domain Song model (public static for use by AlbumRepository).
     */
    public static function entityToDomain(SongEntity $entity): Song
    {
        $id = $entity->getId();
        $publicId = $entity->getPublicId();
        $albumId = $entity->getAlbum()->getId();
        $albumPublicId = $entity->getAlbum()->getPublicId();

        return Song::reconstitute(new SongState(
            id: $id,
            publicId: $publicId,
            album: $albumId,
            title: $entity->getTitle(),
            path: $entity->getPath(),
            size: $entity->getSize(),
            mimeType: $entity->getMimeType(),
            length: $entity->getLength(),
            lyrics: $entity->getLyrics(),
            track: $entity->getTrack(),
            disc: $entity->getDisc(),
            year: $entity->getYear(),
            comment: $entity->getComment(),
            hash: $entity->getHash(),
            bitrate: $entity->getBitrate(),
            sampleRate: $entity->getSampleRate(),
            channels: $entity->getChannels(),
            codec: $entity->getCodec(),
            explicit: $entity->isExplicit(),
            energy: $entity->getEnergy(),
            danceability: $entity->getDanceability(),
            valence: $entity->getValence(),
            acousticness: $entity->getAcousticness(),
            instrumentalness: $entity->getInstrumentalness(),
            liveness: $entity->getLiveness(),
            spechiness: $entity->getSpechiness(),
            loudness: $entity->getLoudness(),
            mbid: $entity->getMbid(),
            discogsId: $entity->getDiscogsId(),
            spotifyId: $entity->getSpotifyId(),
            lockedFields: $entity->getLockedFields(),
            albumPublicId: $albumPublicId,
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            containerFormat: $entity->getContainerFormat(),
            streamIndex: $entity->getStreamIndex(),
            matchedFields: $entity->getMatchedFields(),
            matchCheckedAt: $entity->getMatchCheckedAt(),
            lyricsFromFile: $entity->isLyricsFromFile(),
        ));
    }

    private function toDomain(SongEntity $entity): Song
    {
        return self::entityToDomain($entity);
    }

    private function findEntityOrCreate(Song $song): SongEntity
    {
        $existing = $this->entityManager
            ->getRepository(SongEntity::class)
            ->find($song->getId());

        if ($existing !== null) {
            return $existing;
        }

        $albumEntity = $this->entityManager
            ->getRepository(AlbumEntity::class)
            ->find($song->getAlbumId());

        return new SongEntity(
            $song->getPublicId(),
            $albumEntity,
            $song->getTitle(),
            $song->getPath(),
            $song->getSize(),
            $song->getMimeType(),
            id: $song->getId(),
        );
    }

    private function syncToEntity(Song $song, SongEntity $entity): void
    {
        // Sync the album association so Song::moveToAlbum() persists. Only
        // reassigns when it actually changed, to avoid extra work on saves
        // that never touch the album.
        if (!$entity->getAlbum()->getId()->equals($song->getAlbumId())) {
            $albumEntity = $this->entityManager
                ->getRepository(AlbumEntity::class)
                ->find($song->getAlbumId());
            if ($albumEntity !== null) {
                $entity->setAlbum($albumEntity);
            }
        }

        $entity->setTitle($song->getTitle());
        $entity->setPath($song->getPath());
        $entity->setSize($song->getSize());
        $entity->setMimeType($song->getMimeType());
        $entity->setLength($song->getLength());
        $entity->setLyrics($song->getLyrics());
        $entity->setLyricsFromFile($song->getState()->lyricsFromFile);
        $entity->setTrack($song->getTrack());
        $entity->setDisc($song->getDisc());
        $entity->setYear($song->getYear());
        $entity->setComment($song->getComment());
        $entity->setHash($song->getHash());
        $entity->setBitrate($song->getBitrate());
        $entity->setSampleRate($song->getSampleRate());
        $entity->setChannels($song->getChannels());
        $entity->setCodec($song->getCodec());
        $entity->setContainerFormat($song->getContainerFormat());
        $entity->setStreamIndex($song->getStreamIndex());
        $entity->setExplicit($song->isExplicit());
        $entity->setEnergy($song->getEnergy());
        $entity->setDanceability($song->getDanceability());
        $entity->setValence($song->getValence());
        $entity->setAcousticness($song->getAcousticness());
        $entity->setInstrumentalness($song->getInstrumentalness());
        $entity->setLiveness($song->getLiveness());
        $entity->setSpechiness($song->getSpechiness());
        $entity->setLoudness($song->getLoudness());
        $entity->setMbid($song->getMbid());
        $entity->setDiscogsId($song->getDiscogsId());
        $entity->setSpotifyId($song->getSpotifyId());
        $entity->setLockedFields($song->getLockedFields());
        $entity->setMatchedFields($song->getState()->matchedFields);
        $entity->setMatchCheckedAt($song->getMatchCheckedAt());
    }
}
