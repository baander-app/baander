<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128231000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist independent generation-fenced episode outro analysis and first-credit points.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
CREATE TABLE catalog_outro_runs (
 library_id UUID NOT NULL, season_id UUID NOT NULL,
 requested_generation BIGINT NOT NULL DEFAULT 1, active_generation BIGINT NOT NULL DEFAULT 0,
 completed_generation BIGINT NOT NULL DEFAULT 0, lease_token UUID, lease_until TIMESTAMPTZ,
 due_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(), scratch_bytes BIGINT NOT NULL DEFAULT 0, progress JSONB NOT NULL DEFAULT '{}',
 CONSTRAINT catalog_outro_runs_pkey PRIMARY KEY (library_id, season_id),
 CONSTRAINT fk_catalog_outro_runs_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
 CONSTRAINT fk_catalog_outro_runs_season_id FOREIGN KEY (season_id) REFERENCES tv_seasons(id) ON DELETE CASCADE,
 CONSTRAINT chk_catalog_outro_runs_generation CHECK (requested_generation >= active_generation AND active_generation >= completed_generation AND completed_generation >= 0),
 CONSTRAINT chk_catalog_outro_runs_lease CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
 CONSTRAINT chk_catalog_outro_runs_scratch_bytes CHECK (scratch_bytes BETWEEN 0 AND 268435456),
 CONSTRAINT chk_catalog_outro_runs_progress CHECK (octet_length(progress::text) <= 16777216)
)
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE catalog_outro_windows (
 library_id UUID NOT NULL, season_id UUID NOT NULL, generation BIGINT NOT NULL, window_key TEXT NOT NULL, words BYTEA NOT NULL,
 CONSTRAINT catalog_outro_windows_pkey PRIMARY KEY (library_id, season_id, generation, window_key),
 CONSTRAINT fk_catalog_outro_windows_library_id_season_id FOREIGN KEY (library_id, season_id) REFERENCES catalog_outro_runs(library_id, season_id) ON DELETE CASCADE,
 CONSTRAINT chk_catalog_outro_windows_key CHECK (window_key ~ '^[0-9a-f]{32}$'),
 CONSTRAINT chk_catalog_outro_windows_words CHECK (octet_length(words) <= 6000 AND octet_length(words) % 4 = 0)
)
SQL);
        $this->addSql('CREATE INDEX idx_catalog_outro_runs_season_id ON catalog_outro_runs (season_id)');
        $this->addSql('CREATE INDEX idx_catalog_outro_runs_due_at ON catalog_outro_runs (due_at) WHERE requested_generation > completed_generation');
        $this->addSql(<<<'SQL'
CREATE FUNCTION catalog_dirty_outro_seasons() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE previous JSONB; current_row JSONB; old_library UUID; new_library UUID;
BEGIN
 IF TG_OP <> 'INSERT' THEN previous := to_jsonb(OLD); END IF;
 IF TG_OP <> 'DELETE' THEN current_row := to_jsonb(NEW); END IF;
 IF TG_TABLE_NAME = 'library_file_index' AND TG_OP = 'UPDATE' AND
   (previous->>'hash', previous->>'path', previous->>'available', previous->>'library_id') IS NOT DISTINCT FROM
   (current_row->>'hash', current_row->>'path', current_row->>'available', current_row->>'library_id') THEN RETURN NULL; END IF;
 IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'video_placements' AND
   (previous->>'library_id', previous->>'series_id', previous->>'video_id', previous->>'relative_path') IS NOT DISTINCT FROM
   (current_row->>'library_id', current_row->>'series_id', current_row->>'video_id', current_row->>'relative_path') THEN RETURN NULL; END IF;
 IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_episodes' AND
   (previous->>'series_id', previous->>'season_id', previous->>'episode_number', previous->>'retired') IS NOT DISTINCT FROM
   (current_row->>'series_id', current_row->>'season_id', current_row->>'episode_number', current_row->>'retired') THEN RETURN NULL; END IF;
 IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'tv_seasons' AND
   (previous->>'series_id', previous->>'season_number') IS NOT DISTINCT FROM (current_row->>'series_id', current_row->>'season_number') THEN RETURN NULL; END IF;
 IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'videos' AND
   (previous->>'hash', previous->'probe') IS NOT DISTINCT FROM
   (current_row->>'hash', current_row->'probe') THEN RETURN NULL; END IF;
 IF TG_TABLE_NAME = 'libraries' THEN
   IF OLD.path IS NOT DISTINCT FROM NEW.path THEN RETURN NULL; END IF;
   old_library := NEW.id; new_library := NEW.id;
 ELSIF TG_TABLE_NAME IN ('video_placements', 'library_file_index') THEN
   old_library := (previous->>'library_id')::uuid; new_library := (current_row->>'library_id')::uuid;
 ELSIF TG_TABLE_NAME = 'video_placement_episode' THEN
   SELECT library_id INTO old_library FROM video_placements WHERE id = (previous->>'placement_id')::uuid;
   SELECT library_id INTO new_library FROM video_placements WHERE id = (current_row->>'placement_id')::uuid;
 ELSIF TG_TABLE_NAME IN ('tv_episodes','tv_seasons') THEN
   SELECT library_id INTO old_library FROM tv_series WHERE id = (previous->>'series_id')::uuid;
   SELECT library_id INTO new_library FROM tv_series WHERE id = (current_row->>'series_id')::uuid;
 END IF;
 INSERT INTO catalog_outro_runs (library_id, season_id)
 SELECT series.library_id, season.id FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id
 JOIN libraries library ON library.id = series.library_id
 WHERE library.type = 'tv_show' AND (TG_TABLE_NAME = 'videos' OR series.library_id IN (old_library, new_library)) AND (
 TG_TABLE_NAME = 'libraries'
 OR (TG_TABLE_NAME = 'videos' AND EXISTS (SELECT 1 FROM video_placements p JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id WHERE episode.season_id = season.id AND p.video_id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid)))
 OR (TG_TABLE_NAME = 'video_placements' AND series.id IN ((previous->>'series_id')::uuid, (current_row->>'series_id')::uuid))
 OR (TG_TABLE_NAME = 'tv_seasons' AND season.id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid))
 OR (TG_TABLE_NAME = 'tv_episodes' AND season.id IN ((previous->>'season_id')::uuid, (current_row->>'season_id')::uuid))
 OR (TG_TABLE_NAME = 'video_placement_episode' AND season.id IN
     (SELECT season_id FROM tv_episodes WHERE id IN ((previous->>'episode_id')::uuid, (current_row->>'episode_id')::uuid)
      UNION SELECT episode.season_id FROM video_placement_episode link JOIN tv_episodes episode ON episode.id = link.episode_id
      WHERE link.placement_id IN ((previous->>'placement_id')::uuid, (current_row->>'placement_id')::uuid)))
 OR (TG_TABLE_NAME = 'library_file_index' AND EXISTS (
    SELECT 1 FROM video_placements p JOIN videos v ON v.id = p.video_id
    JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id
    WHERE episode.season_id = season.id AND p.library_id = series.library_id
    AND v.hash IN (previous->>'hash', current_row->>'hash')
    AND rtrim(library.path, '/') || '/' || p.relative_path IN (previous->>'path', current_row->>'path')
 ))
)
 ON CONFLICT (library_id, season_id) DO UPDATE SET requested_generation = catalog_outro_runs.requested_generation + 1, due_at = clock_timestamp();
 RETURN NULL;
END $$
SQL);
        foreach (['video_placements', 'video_placement_episode', 'tv_episodes', 'tv_seasons', 'library_file_index'] as $table) {
            $this->addSql("CREATE TRIGGER outro_analysis_dirty AFTER INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()");
        }
        $this->addSql('CREATE TRIGGER outro_analysis_source AFTER UPDATE OF hash, probe ON videos FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql('CREATE TRIGGER outro_analysis_path AFTER UPDATE OF path ON libraries FOR EACH ROW EXECUTE FUNCTION catalog_dirty_outro_seasons()');
        $this->addSql(<<<'SQL'
CREATE TABLE catalog_outro_decisions (
 link_id UUID NOT NULL, library_id UUID NOT NULL, season_id UUID NOT NULL,
 file_hash TEXT NOT NULL, evidence_version TEXT NOT NULL, source TEXT NOT NULL,
 start_ms INTEGER, evidence_hash TEXT NOT NULL, generation BIGINT NOT NULL,
 CONSTRAINT catalog_outro_decisions_pkey PRIMARY KEY (link_id),
 CONSTRAINT fk_catalog_outro_decisions_link_id FOREIGN KEY (link_id) REFERENCES video_placement_episode(id) ON DELETE CASCADE,
 CONSTRAINT fk_catalog_outro_decisions_library_id_season_id FOREIGN KEY (library_id, season_id) REFERENCES catalog_outro_runs(library_id, season_id) ON DELETE CASCADE,
 CONSTRAINT chk_catalog_outro_decisions_source CHECK (source IN ('chapter', 'fingerprint')),
 CONSTRAINT chk_catalog_outro_decisions_evidence CHECK (file_hash <> '' AND evidence_version <> '' AND evidence_hash ~ '^[0-9a-f]{16}$'),
 CONSTRAINT chk_catalog_outro_decisions_boundary CHECK (start_ms IS NULL OR start_ms >= 0),
 CONSTRAINT chk_catalog_outro_decisions_generation CHECK (generation > 0)
)
SQL);
        $this->addSql('CREATE INDEX idx_catalog_outro_decisions_library_id_season_id ON catalog_outro_decisions (library_id, season_id)');
        $this->addSql(<<<'SQL'
INSERT INTO catalog_outro_runs (library_id, season_id)
SELECT DISTINCT placement.library_id, episode.season_id
FROM video_placements placement
JOIN libraries library ON library.id = placement.library_id
JOIN videos video ON video.id = placement.video_id
JOIN video_placement_episode link ON link.placement_id = placement.id
JOIN tv_episodes episode ON episode.id = link.episode_id
JOIN library_file_index file ON file.library_id = library.id
 AND file.path = rtrim(library.path, '/') || '/' || placement.relative_path AND file.hash = video.hash AND file.available
WHERE library.type = 'tv_show' AND episode.season_id IS NOT NULL
ON CONFLICT (library_id, season_id) DO NOTHING
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing outro decisions would discard analyzed episode evidence.');
    }
}
