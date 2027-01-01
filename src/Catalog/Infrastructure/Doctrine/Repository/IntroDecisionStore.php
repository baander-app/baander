<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\IntroDecisionEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEpisodeEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeasonEntity;
use App\Library\Application\Port\LibraryFileAvailabilityInterface;
use InvalidArgumentException;
use PDO;

final readonly class IntroDecisionStore implements IntroDecisionStoreInterface
{
    private const string LOCKED_PLACEMENT_SOURCE_SQL = <<<'SQL'
        SELECT pe.id AS link_id, p.id AS placement_id, p.public_id AS placement_public_id, p.library_id, e.id AS episode_id, v.id AS video_id,
               e.public_id AS episode_public_id, v.public_id AS video_public_id, v.hash AS file_hash,
               fi.path, v.probe, e.episode_number, e.name AS episode_title, s.season_number
        FROM video_placement_episode pe
        JOIN video_placements p ON p.id = pe.placement_id
        JOIN tv_episodes e ON e.id = pe.episode_id
        LEFT JOIN tv_seasons s ON s.id = e.season_id
        JOIN videos v ON v.id = p.video_id
        JOIN libraries l ON l.id = p.library_id
        JOIN library_file_index fi ON fi.library_id = p.library_id
            AND fi.path = rtrim(l.path, '/') || '/' || p.relative_path
            AND fi.hash = v.hash AND fi.available
        SQL;

    private Connection $connection;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LibraryFileAvailabilityInterface $files,
    ) {
        $this->connection = $entityManager->getConnection();
    }

    private function placementDql(): string
    {
        return "SELECT pe.id AS link_id, p.id AS placement_id, p.publicId AS placement_public_id, l.id AS library_id, e.id AS episode_id, v.id AS video_id,
            e.publicId AS episode_public_id, v.publicId AS video_public_id, v.hash AS file_hash,
            CONCAT(CONCAT(TRIM(TRAILING '/' FROM l.path), '/'), p.relativePath) AS path,
            v.probe AS probe, e.episodeNumber AS episode_number, e.name AS episode_title, s.seasonNumber AS season_number
            FROM " . VideoPlacementEpisodeEntity::class . ' pe
            JOIN pe.placement p JOIN pe.episode e LEFT JOIN e.season s JOIN p.video v JOIN p.library l ';
    }

    public function find(Uuid $linkId): ?IntroDecision
    {
        return $this->findForLinks([$linkId])[$linkId->toString()] ?? null;
    }

    public function findForLinks(array $linkIds): array
    {
        $decisions = [];
        $ids = array_map(static fn (Uuid $id): string => $id->toString(), $linkIds);
        $chunks = $ids |> array_unique(...) |> array_values(...) |> (static fn (array $values): array => array_chunk($values, 500));
        foreach ($chunks as $chunk) {
            $rows = $this->entityManager->createQuery(
                "SELECT d.linkId AS link_id, d.fileHash AS file_hash, d.evidenceVersion AS evidence_version, d.source AS source,
                    l.id AS library_id, CONCAT(CONCAT(TRIM(TRAILING '/' FROM l.path), '/'), p.relativePath) AS path,
                    d.outcome AS outcome, d.startMs AS start_ms, d.endMs AS end_ms
                 FROM " . IntroDecisionEntity::class . ' d
                 JOIN ' . VideoPlacementEpisodeEntity::class . ' pe WITH pe.id = d.linkId
                 JOIN pe.placement p JOIN p.video v JOIN p.library l
                 WHERE d.linkId IN (:links) AND d.segmentType = \'intro\' AND d.fileHash = v.hash',
            )->setParameter('links', $chunk)->getArrayResult();
            foreach ($this->currentRows($rows) as $row) {
                $linkId = (string) $row['link_id'];
                $decisions[$linkId] = new IntroDecision(
                    Uuid::fromString($linkId),
                    (string) $row['file_hash'],
                    (string) $row['evidence_version'],
                    (string) $row['source'],
                    (string) $row['outcome'],
                    $row['start_ms'] === null ? null : (int) $row['start_ms'],
                    $row['end_ms'] === null ? null : (int) $row['end_ms'],
                );
            }
        }

        return $decisions;
    }

    public function saveManual(IntroDecision $decision): bool
    {
        if ($decision->source !== 'manual') {
            throw new InvalidArgumentException('A manual decision requires the manual source.');
        }

        return $this->save($decision, true);
    }

    public function saveAutomatic(IntroDecision $decision): bool
    {
        if ($decision->source === 'manual') {
            throw new InvalidArgumentException('Automatic analysis cannot publish a manual decision.');
        }

        return $this->save($decision, false);
    }

    private function save(IntroDecision $decision, bool $manual): bool
    {
        return $this->connection->transactional(function () use ($decision, $manual): bool {
            $placement = $this->lockPlacement($decision->linkId, $decision->fileHash, !$manual);
            if ($placement === null) {
                return false;
            }
            if ($decision->endMs !== null) {
                if ($placement->durationMs === null || $decision->endMs > $placement->durationMs) {
                    throw new InvalidArgumentException('The intro must end within the current probed video duration.');
                }
                $overlap = $this->entityManager->createQuery(
                    'SELECT d.id FROM ' . IntroDecisionEntity::class . ' d
                     JOIN ' . VideoPlacementEpisodeEntity::class . ' pe WITH pe.id = d.linkId
                     WHERE IDENTITY(pe.placement) = :placement AND d.linkId <> :link
                       AND d.fileHash = :hash AND d.outcome = :outcome
                       AND d.startMs < :end AND d.endMs > :start',
                )->setParameters([
                    'placement' => $placement->placementId->toString(),
                    'link' => $decision->linkId->toString(),
                    'hash' => $decision->fileHash,
                    'outcome' => 'interval',
                    'start' => $decision->startMs,
                    'end' => $decision->endMs,
                ])->setMaxResults(1)->getOneOrNullResult();
                if ($overlap !== null) {
                    if ($manual) {
                        throw new InvalidArgumentException('The intro overlaps another episode intro in this file.');
                    }

                    return false;
                }
            }

            // DQL has no ON CONFLICT form for the atomic manual-source fence.
            return $this->connection->executeStatement(<<<'SQL'
                INSERT INTO catalog_intro_decisions
                    (id, link_id, segment_type, file_hash, evidence_version, source, outcome, start_ms, end_ms)
                VALUES (:id, :link, 'intro', :hash, :version, :source, :outcome, :start, :end)
                ON CONFLICT (link_id, segment_type) DO UPDATE SET
                    file_hash = EXCLUDED.file_hash, evidence_version = EXCLUDED.evidence_version,
                    source = EXCLUDED.source, outcome = EXCLUDED.outcome,
                    start_ms = EXCLUDED.start_ms, end_ms = EXCLUDED.end_ms
                WHERE :manual OR catalog_intro_decisions.source <> 'manual'
                    OR catalog_intro_decisions.file_hash <> EXCLUDED.file_hash
                SQL, [
                    'id' => Uuid::v7()->toString(),
                    'link' => $decision->linkId->toString(),
                    'hash' => $decision->fileHash,
                    'version' => $decision->evidenceVersion,
                    'source' => $decision->source,
                    'outcome' => $decision->outcome,
                    'start' => $decision->startMs,
                    'end' => $decision->endMs,
                    'manual' => $manual,
                ], ['manual' => ParameterType::BOOLEAN]) === 1;
        });
    }

    public function deleteAutomatic(Uuid $linkId, string $expectedHash): bool
    {
        return $this->connection->transactional(function () use ($linkId, $expectedHash): bool {
            if ($this->lockPlacement($linkId, $expectedHash, true) === null) {
                return false;
            }

            return $this->entityManager->createQuery(
                'DELETE FROM ' . IntroDecisionEntity::class . " d
                 WHERE d.linkId = :link AND d.segmentType = 'intro' AND d.fileHash = :hash AND d.source <> 'manual'",
            )->setParameters(['link' => $linkId->toString(), 'hash' => $expectedHash])->execute() === 1;
        });
    }

    private function lockPlacement(Uuid $linkId, string $fileHash, bool $automatic): ?IntroPlacement
    {
        // DQL cannot express these per-relation locks across the source-index boundary.
        // Lock in library, file, placement order; analysis publication takes the same order
        // before its run lock. A separate final statement observes committed replacements.
        $params = ['link' => $linkId->toString(), 'hash' => $fileHash, 'automatic' => $automatic];
        $types = ['automatic' => ParameterType::BOOLEAN];
        $this->connection->executeQuery(self::LOCKED_PLACEMENT_SOURCE_SQL . "\n" . <<<'SQL'
            WHERE pe.id = :link AND v.hash = :hash AND l.type = 'tv_show'
              AND (NOT :automatic OR l.intro_analysis_enabled)
            FOR SHARE OF l
            SQL, $params, $types)->free();
        $this->connection->executeQuery(self::LOCKED_PLACEMENT_SOURCE_SQL . "\n" . <<<'SQL'
            WHERE pe.id = :link AND v.hash = :hash AND l.type = 'tv_show'
              AND (NOT :automatic OR l.intro_analysis_enabled)
            FOR SHARE OF fi
            SQL, $params, $types)->free();
        $row = $this->connection->fetchAssociative(self::LOCKED_PLACEMENT_SOURCE_SQL . "\n" . <<<'SQL'
            WHERE pe.id = :link AND v.hash = :hash AND l.type = 'tv_show'
              AND (NOT :automatic OR l.intro_analysis_enabled)
            FOR NO KEY UPDATE OF p FOR SHARE OF v, pe
            SQL, $params, $types);

        return $row === false ? null : $this->placement($row);
    }

    public function forPlayback(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array
    {
        $read = function () use ($episodeId, $videoId, $scope): ?array {
            $placement = $this->findPlacement($episodeId, $videoId, $scope);
            if ($placement === null) {
                return null;
            }

            return ['placement' => $placement, 'intervals' => $this->introSegmentsForPlacement($placement->placementId)];
        };
        // Caller-owned native transactions can exist outside DBAL's nesting counter.
        $native = $this->connection->getNativeConnection();
        if ($this->connection->isTransactionActive() || ($native instanceof PDO && $native->inTransaction())) {
            return $read();
        }

        return $this->connection->transactional(function (Connection $connection) use ($read): ?array {
            // The Library port uses this connection, so its observations share the placement snapshot.
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }

    public function findPlacement(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?IntroPlacement
    {
        $rows = $this->entityManager->createQuery(
            $this->placementDql() . ' WHERE e.publicId = :episode AND v.publicId = :video ORDER BY p.id',
        )->setParameters(['episode' => $episodeId->toString(), 'video' => $videoId->toString()])->getArrayResult();
        $allowed = array_filter($rows, static fn (array $row): bool => $scope->allows(Uuid::fromString((string) $row['library_id']))) |> array_values(...);
        return $this->placements($this->currentRows($allowed))[0] ?? null;
    }

    public function seasonPlacements(Uuid $libraryId, Uuid $seasonId): array
    {
        $rows = $this->entityManager->createQuery(
            $this->placementDql() . ' WHERE l.id = :library AND IDENTITY(e.season) = :season ORDER BY e.episodeNumber, e.id, v.id',
        )->setParameters(['library' => $libraryId->toString(), 'season' => $seasonId->toString()])->getArrayResult();

        return $this->placements($this->currentRows($rows));
    }

    public function seasons(Uuid $libraryId): array
    {
        return $this->entityManager->createQuery(
            'SELECT DISTINCT s.publicId AS seasonId, s.seasonNumber AS seasonNumber, series.name AS seriesTitle
             FROM ' . TvSeasonEntity::class . ' s JOIN s.series series
             JOIN App\\Catalog\\Infrastructure\\Doctrine\\Entity\\TvEpisodeEntity e WITH IDENTITY(e.season) = s.id
             JOIN ' . VideoPlacementEpisodeEntity::class . ' pe WITH IDENTITY(pe.episode) = e.id JOIN pe.placement p
             WHERE IDENTITY(p.library) = :library ORDER BY seriesTitle, seasonNumber, seasonId',
        )->setParameter('library', $libraryId->toString())->getScalarResult();
    }

    public function resolveSeason(Uuid $libraryId, PublicId $seasonId): ?Uuid
    {
        $row = $this->entityManager->createQuery(
            'SELECT DISTINCT s.id AS id FROM ' . TvSeasonEntity::class . ' s
             JOIN App\\Catalog\\Infrastructure\\Doctrine\\Entity\\TvEpisodeEntity e WITH IDENTITY(e.season) = s.id
             JOIN ' . VideoPlacementEpisodeEntity::class . ' pe WITH IDENTITY(pe.episode) = e.id JOIN pe.placement p
             WHERE s.publicId = :season AND IDENTITY(p.library) = :library',
        )->setParameters(['season' => $seasonId->toString(), 'library' => $libraryId->toString()])->setMaxResults(1)->getOneOrNullResult();

        return $row === null ? null : Uuid::fromString((string) $row['id']);
    }

    public function introSegmentsForPlacement(Uuid $placementId): array
    {
        $rows = $this->entityManager->createQuery(
            "SELECT e.publicId AS episodePublicId, d.startMs AS startMs, d.endMs AS endMs,
                l.id AS library_id, v.hash AS file_hash,
                CONCAT(CONCAT(TRIM(TRAILING '/' FROM l.path), '/'), p.relativePath) AS path
             FROM " . IntroDecisionEntity::class . ' d
             JOIN ' . VideoPlacementEpisodeEntity::class . " pe WITH pe.id = d.linkId
             JOIN pe.episode e JOIN pe.placement p JOIN p.video v JOIN p.library l
             WHERE p.id = :placement AND d.segmentType = 'intro' AND d.outcome = 'interval' AND d.fileHash = v.hash
             ORDER BY d.startMs, e.id",
        )->setParameter('placement', $placementId->toString())->getArrayResult();

        return array_map(static fn (array $row): array => [
            'episodePublicId' => (string) $row['episodePublicId'],
            'startMs' => (int) $row['startMs'],
            'endMs' => (int) $row['endMs'],
        ], $this->currentRows($rows));
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function currentRows(array $rows): array
    {
        $paths = [];
        foreach ($rows as $row) {
            $paths[(string) $row['library_id']][] = (string) $row['path'];
        }
        $hashes = [];
        foreach ($paths as $library => $libraryPaths) {
            $hashes[$library] = $this->files->findAvailableHashesByPaths(Uuid::fromString($library), $libraryPaths);
        }

        return array_filter($rows, static fn (array $row): bool =>
            ($hashes[(string) $row['library_id']][(string) $row['path']] ?? null) === $row['file_hash']) |> array_values(...);
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<IntroPlacement>
     */
    private function placements(array $rows): array
    {
        $ids = array_map(static fn (array $row): string => (string) $row['placement_id'], $rows);
        $ids = array_unique($ids) |> array_values(...);
        $memberships = [];
        $publicIds = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $links = $this->entityManager->createQuery(
                'SELECT IDENTITY(link.placement) AS placement_id, episode.id AS episode_id,
                    season.seasonNumber AS season_number, episode.episodeNumber AS episode_number, episode.publicId AS episode_public_id
                 FROM ' . VideoPlacementEpisodeEntity::class . ' link
                 JOIN link.episode episode LEFT JOIN episode.season season
                 WHERE IDENTITY(link.placement) IN (:placements)
                 ORDER BY link.sortOrder, episode.id',
            )->setParameter('placements', $chunk)->getArrayResult();
            foreach ($links as $link) {
                $publicIds[(string) $link['placement_id']][(string) $link['episode_id']] = (string) $link['episode_public_id'];
                $memberships[(string) $link['placement_id']][] = [
                    'episodeId' => (string) $link['episode_id'],
                    'seasonNumber' => $link['season_number'] === null ? null : (int) $link['season_number'],
                    'episodeNumber' => $link['episode_number'] === null ? null : (int) $link['episode_number'],
                ];
            }
        }

        return array_map(fn (array $row): IntroPlacement =>
            $this->placement($row, $memberships[(string) $row['placement_id']] ?? [], $publicIds[(string) $row['placement_id']] ?? []), $rows);
    }

    /** @param array<string, mixed> $row
     * @param list<array{episodeId: string, seasonNumber: ?int, episodeNumber: ?int}> $fileEpisodes
     * @param array<string,string> $episodePublicIds
     */
    private function placement(array $row, array $fileEpisodes = [], array $episodePublicIds = []): IntroPlacement
    {
        $probe = is_string($row['probe']) ? json_decode($row['probe'], true, flags: JSON_THROW_ON_ERROR) : $row['probe'];
        $duration = $probe['duration'] ?? null;

        return new IntroPlacement(
            linkId: Uuid::fromString((string) $row['link_id']),
            libraryId: Uuid::fromString((string) $row['library_id']),
            episodeId: Uuid::fromString((string) $row['episode_id']),
            videoId: Uuid::fromString((string) $row['video_id']),
            episodePublicId: new PublicId((string) $row['episode_public_id']),
            videoPublicId: new PublicId((string) $row['video_public_id']),
            fileHash: (string) $row['file_hash'],
            path: (string) $row['path'],
            probe: $probe,
            durationMs: is_numeric($duration) && (float) $duration > 0 ? (int) floor((float) $duration * 1000) : null,
            placementId: Uuid::fromString((string) $row['placement_id']),
            placementPublicId: new PublicId((string) $row['placement_public_id']),
            episodeNumber: $row['episode_number'] === null ? null : (int) $row['episode_number'],
            episodeTitle: (string) $row['episode_title'],
            seasonNumber: $row['season_number'] === null ? null : (int) $row['season_number'],
            fileEpisodes: $fileEpisodes,
            episodePublicIds: $episodePublicIds,
        );
    }
}
