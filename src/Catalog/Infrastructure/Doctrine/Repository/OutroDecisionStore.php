<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Repository;

use App\Catalog\Application\Model\OutroDecision;
use App\Catalog\Application\Port\OutroDecisionStoreInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

final readonly class OutroDecisionStore implements OutroDecisionStoreInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(Uuid $linkId): ?OutroDecision
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT decision.*
            FROM catalog_outro_decisions decision
            JOIN video_placement_episode link ON link.id = decision.link_id
            JOIN video_placements placement ON placement.id = link.placement_id
            JOIN videos video ON video.id = placement.video_id
            JOIN tv_episodes episode ON episode.id = link.episode_id
            JOIN catalog_outro_runs run ON run.library_id = decision.library_id AND run.season_id = decision.season_id
            WHERE decision.link_id = :link
              AND decision.library_id = placement.library_id AND decision.season_id = episode.season_id
              AND decision.file_hash = video.hash
              AND decision.generation = run.requested_generation AND decision.generation = run.completed_generation
            SQL, ['link' => $linkId->toString()]);
        if ($row === false) {
            return null;
        }

        return new OutroDecision(
            linkId: $linkId,
            fileHash: $row['file_hash'],
            evidenceVersion: $row['evidence_version'],
            source: $row['source'],
            startMs: $row['start_ms'] === null ? null : (int) $row['start_ms'],
            evidenceHash: $row['evidence_hash'],
            generation: (int) $row['generation'],
        );
    }

    public function save(OutroDecision $decision, Uuid $libraryId, Uuid $seasonId, int $generation): bool
    {
        if ($decision->generation !== $generation) {
            throw new \InvalidArgumentException('Outro decision generation does not match its publication.');
        }

        return $this->connection->executeStatement(<<<'SQL'
            INSERT INTO catalog_outro_decisions
                (link_id, library_id, season_id, file_hash, evidence_version, source, start_ms, evidence_hash, generation)
            SELECT link.id, placement.library_id, episode.season_id, :hash, :version, :source, :start, :evidence, :generation
            FROM video_placement_episode link
            JOIN video_placements placement ON placement.id = link.placement_id
            JOIN tv_episodes episode ON episode.id = link.episode_id
            JOIN videos video ON video.id = placement.video_id
            JOIN catalog_outro_runs run ON run.library_id = placement.library_id AND run.season_id = episode.season_id
            WHERE link.id = :link AND placement.library_id = :library AND episode.season_id = :season
              AND video.hash = :hash AND run.requested_generation = :generation
            ON CONFLICT (link_id) DO UPDATE SET
                library_id = EXCLUDED.library_id, season_id = EXCLUDED.season_id,
                file_hash = EXCLUDED.file_hash, evidence_version = EXCLUDED.evidence_version,
                source = EXCLUDED.source, start_ms = EXCLUDED.start_ms,
                evidence_hash = EXCLUDED.evidence_hash, generation = EXCLUDED.generation
            SQL, [
                'link' => $decision->linkId->toString(),
                'library' => $libraryId->toString(),
                'season' => $seasonId->toString(),
                'hash' => $decision->fileHash,
                'version' => $decision->evidenceVersion,
                'source' => $decision->source,
                'start' => $decision->startMs,
                'evidence' => $decision->evidenceHash,
                'generation' => $generation,
            ]) !== 0;
    }
}
