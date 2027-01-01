<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Catalog\Application\Model\OutroDecision;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use Doctrine\DBAL\ParameterType;
use App\Catalog\Application\Port\OutroAnalysisRunStoreInterface;
use App\Catalog\Application\Port\OutroDecisionStoreInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;

final readonly class DbalOutroAnalysisRuns implements OutroAnalysisRunStoreInterface
{
    public function __construct(private Connection $connection, private OutroDecisionStoreInterface $decisions)
    {
    }

    public function requestSeason(Uuid $libraryId, Uuid $seasonId): void
    {
        // The upsert advances the generation atomically with source invalidation.
        $count = $this->connection->executeStatement(<<<'SQL'
INSERT INTO catalog_outro_runs (library_id, season_id)
SELECT series.library_id, season.id FROM tv_seasons season
JOIN tv_series series ON series.id = season.series_id
JOIN libraries library ON library.id = series.library_id
WHERE season.id = :season AND library.id = :library AND library.type = 'tv_show'
ON CONFLICT (library_id, season_id) DO UPDATE
SET requested_generation = catalog_outro_runs.requested_generation + 1, due_at = clock_timestamp()
SQL, ['library' => $libraryId->toString(), 'season' => $seasonId->toString()]);
        if ($count === 0) {
            throw new \InvalidArgumentException('Outro analysis requires a TV library and a season belonging to it.');
        }
    }

    public function claim(?string $library = null, ?string $season = null): ?array
    {
        return $this->connection->transactional(function () use ($library, $season): ?array {
            // SKIP LOCKED gives each concurrent worker a different due season.
            $row = $this->connection->fetchAssociative(<<<'SQL'
SELECT run.* FROM catalog_outro_runs run JOIN libraries library ON library.id = run.library_id
WHERE run.requested_generation > run.completed_generation
AND (CAST(:library AS UUID) IS NULL OR run.library_id = :library) AND (CAST(:season AS UUID) IS NULL OR run.season_id = :season)
AND run.due_at <= clock_timestamp() AND (run.lease_until IS NULL OR run.lease_until < clock_timestamp())
ORDER BY run.due_at, run.library_id, run.season_id FOR UPDATE OF run SKIP LOCKED LIMIT 1
SQL, ['library' => $library, 'season' => $season]);
            if ($row === false) {
                return null;
            }
            $token = Uuid::v7()->toString();
            $generation = (int) $row['requested_generation'];
            $state = (int) $row['active_generation'] === $generation ? json_decode($row['progress'], true, flags: JSON_THROW_ON_ERROR) : [];
            if ((int) $row['active_generation'] !== $generation) {
                $this->connection->executeStatement('DELETE FROM catalog_outro_windows WHERE library_id = :library AND season_id = :season', ['library' => $row['library_id'], 'season' => $row['season_id']]);
                $this->connection->executeStatement('UPDATE catalog_outro_runs SET scratch_bytes = 0 WHERE library_id = :library AND season_id = :season', ['library' => $row['library_id'], 'season' => $row['season_id']]);
            }
            $this->connection->executeStatement(<<<'SQL'
UPDATE catalog_outro_runs SET lease_token = :token, lease_until = clock_timestamp() + interval '90 seconds',
active_generation = :generation, progress = :progress WHERE library_id = :library AND season_id = :season
SQL, ['token' => $token, 'generation' => $generation, 'progress' => json_encode($state, JSON_THROW_ON_ERROR), 'library' => $row['library_id'], 'season' => $row['season_id']]);
            return ['library' => $row['library_id'], 'season' => $row['season_id'], 'token' => $token, 'generation' => $generation, 'state' => $state];
        });
    }

    public function current(array $claim): bool
    {
        // Token, generation and database time jointly fence replaced or expired claims.
        return (bool) $this->connection->fetchOne(<<<'SQL'
SELECT 1 FROM catalog_outro_runs run JOIN libraries library ON library.id = run.library_id
WHERE run.library_id = :library AND run.season_id = :season AND run.lease_token = :token
AND run.requested_generation = :generation AND run.lease_until > clock_timestamp()
SQL, $this->parameters($claim));
    }

    public function finish(array $claim, array $state, bool $complete, array $results): bool
    {
        if (count($results) > 25) {
            throw new \InvalidArgumentException('An outro publication turn accepts at most 25 decisions.');
        }
        return $this->connection->transactional(function () use ($claim, $state, $complete, $results): bool {
            $this->connection->executeStatement("SET LOCAL lock_timeout = '2s'");
            // Placement writers take the series lock before changing episode links.
            $this->connection->fetchOne('SELECT series.id FROM tv_series series JOIN tv_seasons season ON season.series_id = series.id WHERE season.id = :season FOR NO KEY UPDATE OF series', ['season' => $claim['season']]);
            $this->connection->fetchOne('SELECT id FROM libraries WHERE id = :library FOR SHARE', ['library' => $claim['library']]);
            if ($results !== []) {
                $parameters = ['season' => $claim['season'], 'links' => array_keys($results)];
                $types = ['links' => ArrayParameterType::STRING];
                $this->connection->fetchFirstColumn(<<<'SQL'
SELECT fi.id FROM library_file_index fi JOIN libraries library ON library.id = fi.library_id
JOIN video_placements p ON p.library_id = library.id AND fi.path = rtrim(library.path, '/') || '/' || p.relative_path
JOIN video_placement_episode link ON link.placement_id = p.id
JOIN tv_episodes episode ON episode.id = link.episode_id
WHERE episode.season_id = :season AND link.id IN (:links) ORDER BY fi.id FOR SHARE OF fi
SQL, $parameters, $types);
                $this->connection->fetchFirstColumn(<<<'SQL'
SELECT p.id FROM video_placements p JOIN video_placement_episode link ON link.placement_id = p.id
JOIN tv_episodes episode ON episode.id = link.episode_id JOIN videos video ON video.id = p.video_id
WHERE episode.season_id = :season AND link.id IN (:links) ORDER BY p.id, link.id FOR NO KEY UPDATE OF p FOR SHARE OF link, video
SQL, $parameters, $types);
            }
            // Lock the claim before the final lease check and decision publication.
            $this->connection->fetchOne('SELECT season_id FROM catalog_outro_runs WHERE library_id = :library AND season_id = :season FOR UPDATE', ['library' => $claim['library'], 'season' => $claim['season']]);
            if (!$this->current($claim)) {
                return false;
            }
            $state = $this->saveWindows($claim, $state);
            foreach ($results as $link => $result) {
                $hash = $state['hashes'][$link] ?? null;
                if (!is_string($hash)) {
                    continue;
                }
                $evidenceHash = $state['evidenceHashes'][$link] ?? null;
                if (!is_string($evidenceHash)) {
                    continue;
                }
                $this->decisions->save(
                    new OutroDecision(
                        linkId: Uuid::fromString($link),
                        fileHash: $hash,
                        evidenceVersion: (string) ($state['version'] ?? 'outro-v1'),
                        source: $result['source'] ?? 'chapter',
                        startMs: $result['startMs'] ?? null,
                        evidenceHash: $evidenceHash,
                        generation: (int) $claim['generation'],
                    ),
                    Uuid::fromString($claim['library']),
                    Uuid::fromString($claim['season']),
                    (int) $claim['generation'],
                );
            }
            if (!$this->current($claim)) {
                throw new \RuntimeException('The outro publication lease expired.');
            }
            $progress = $complete ? '{}' : json_encode($state, JSON_THROW_ON_ERROR);
            $progressBytes = (int) $this->connection->fetchOne('SELECT octet_length(CAST(:progress AS jsonb)::text)', ['progress' => $progress]);
            if ($progressBytes > 16777216) {
                throw new IntroAnalysisCapacityExceeded('Outro analysis metadata exceeds its 16 MiB budget.');
            }
            if ($complete) {
                $this->clearWindows($claim);
            }
            // Advance completion with its decisions; readers reject unfinished generations.
            $this->connection->executeStatement(<<<'SQL'
UPDATE catalog_outro_runs SET progress = :progress, completed_generation = CASE WHEN :complete THEN :generation ELSE completed_generation END,
lease_token = NULL, lease_until = NULL, due_at = clock_timestamp() + CASE WHEN :retry THEN interval '60 seconds' ELSE interval '0 seconds' END WHERE library_id = :library AND season_id = :season AND lease_token = :token
SQL, [...$this->parameters($claim), 'complete' => $complete ? 'true' : 'false', 'progress' => $progress, 'retry' => ($state['retryPending'] ?? false) ? 'true' : 'false']);
            return true;
        });
    }

    public function release(array $claim, bool $cancelled = false, bool $discardProgress = false): void
    {
        $this->connection->transactional(function () use ($claim, $cancelled, $discardProgress): void {
            $locked = $this->connection->fetchOne('SELECT 1 FROM catalog_outro_runs WHERE library_id = :library AND season_id = :season AND lease_token = :token FOR UPDATE', array_diff_key($this->parameters($claim), ['generation' => true]));
            if ($locked === false) {
                return;
            }
            if ($cancelled || $discardProgress) {
                $this->clearWindows($claim);
            }
            $this->connection->executeStatement(<<<'SQL'
UPDATE catalog_outro_runs SET lease_token = NULL, lease_until = NULL,
progress = CASE WHEN :discard THEN '{}'::jsonb ELSE progress END,
completed_generation = CASE WHEN :cancelled THEN :generation ELSE completed_generation END,
due_at = clock_timestamp() + interval '60 seconds'
WHERE library_id = :library AND season_id = :season AND lease_token = :token
SQL, [...$this->parameters($claim), 'cancelled' => $cancelled ? 'true' : 'false', 'discard' => ($cancelled || $discardProgress) ? 'true' : 'false']);
        });
    }

    public function loadWindow(array $claim, string $key): array
    {
        $bytes = $this->connection->fetchOne(<<<'SQL'
SELECT words FROM catalog_outro_windows WHERE library_id = :library AND season_id = :season AND generation = :generation AND window_key = :key
SQL, ['library' => $claim['library'], 'season' => $claim['season'], 'generation' => $claim['generation'], 'key' => $key]);
        if (is_resource($bytes)) {
            $stream = $bytes;
            $bytes = stream_get_contents($stream, 6001);
            fclose($stream);
        }
        if (!is_string($bytes) || strlen($bytes) > 6000 || strlen($bytes) % 4 !== 0) {
            throw new IntroAnalysisScratchMissing('A saved outro fingerprint is missing or invalid; the generation will restart.');
        }
        return array_values(unpack('V*', $bytes) ?: []);
    }

    /**
     * @param array<string, mixed> $claim
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function saveWindows(array $claim, array $state): array
    {
        $newWindows = 0;
        foreach ($state['windows'] ?? [] as $index => $window) {
            if (!isset($window['words'])) {
                continue;
            }
            if (++$newWindows > 1) {
                throw new IntroAnalysisCapacityExceeded('An outro turn may persist only one extracted window.');
            }
            if (count($window['words']) > 1500 || !is_string($window['key'] ?? null)) {
                throw new IntroAnalysisCapacityExceeded('An outro fingerprint exceeds its 1500-word window budget.');
            }
            $bytes = pack('V*', ...$window['words']);
            $inserted = $this->connection->executeStatement(<<<'SQL'
INSERT INTO catalog_outro_windows (library_id, season_id, generation, window_key, words)
VALUES (:library, :season, :generation, :key, :words) ON CONFLICT DO NOTHING
SQL, ['library' => $claim['library'], 'season' => $claim['season'], 'generation' => $claim['generation'], 'key' => $window['key'], 'words' => $bytes], ['words' => ParameterType::BINARY]);
            if ($inserted !== 0) {
                // Enforce the shared scratch budget in the same write that consumes it.
                $updated = $this->connection->executeStatement(<<<'SQL'
UPDATE catalog_outro_runs SET scratch_bytes = scratch_bytes + :bytes
WHERE library_id = :library AND season_id = :season AND scratch_bytes + :bytes <= 268435456
SQL, ['bytes' => strlen($bytes), 'library' => $claim['library'], 'season' => $claim['season']]);
                if ($updated === 0) {
                    throw new IntroAnalysisCapacityExceeded('Automatic outro analysis stopped at its 256 MiB fingerprint limit.');
                }
            }
            unset($state['windows'][$index]['words']);
        }
        return $state;
    }

    /** @param array<string, mixed> $claim */
    private function clearWindows(array $claim): void
    {
        $parameters = ['library' => $claim['library'], 'season' => $claim['season']];
        $this->connection->executeStatement('DELETE FROM catalog_outro_windows WHERE library_id = :library AND season_id = :season', $parameters);
        $this->connection->executeStatement('UPDATE catalog_outro_runs SET scratch_bytes = 0 WHERE library_id = :library AND season_id = :season', $parameters);
    }

    public function pending(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT 1 FROM catalog_outro_runs run JOIN libraries library ON library.id = run.library_id WHERE run.requested_generation > run.completed_generation AND run.due_at <= clock_timestamp() AND (run.lease_until IS NULL OR run.lease_until < clock_timestamp()) LIMIT 1");
    }

    public function status(string $library, string $season): array
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
SELECT run.requested_generation > run.completed_generation AS pending,
 run.due_at <= clock_timestamp() AND (run.lease_until IS NULL OR run.lease_until < clock_timestamp()) AS ready
FROM catalog_outro_runs run JOIN libraries library ON library.id = run.library_id
WHERE run.library_id = :library AND run.season_id = :season
SQL, ['library' => $library, 'season' => $season]);
        return ['pending' => $row !== false && (bool) $row['pending'], 'ready' => $row !== false && (bool) $row['ready']];
    }

    /**
     * @param array<string, mixed> $claim
     * @return array<string, mixed>
     */
    private function parameters(array $claim): array
    {
        return array_intersect_key($claim, array_flip(['library', 'season', 'token', 'generation']));
    }
}
