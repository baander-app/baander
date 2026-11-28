<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128232000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fence episodic autoplay by viewing generation and persist cancellation.';
    }

    private const string CAPTURE_COLUMNS = 'id,public_id,user_id,active_device_id,queue,current_track_index,playback_state,created_at,revision,media,desired_state,observed_state,selected_destination_id,active_incarnation_id';

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listening_sessions ADD viewing_generation UUID DEFAULT NULL, ADD previous_viewing_generation UUID DEFAULT NULL, ADD autoplay_cancelled BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE playback_commands DROP CONSTRAINT playback_commands_type_check');
        $this->addSql("ALTER TABLE playback_commands ADD CONSTRAINT playback_commands_type_check CHECK(type IN ('prepare','quiesce','start','stop','play','pause','seek','load','observe','volume','queue','advance'))");
        $this->addSql('DROP INDEX idx_playback_commands_pending_controls');
        $this->addSql("CREATE INDEX idx_playback_commands_pending_controls ON playback_commands (session_id, created_at) WHERE acknowledged_at IS NULL AND type IN ('play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'advance')");
        $this->capture(self::CAPTURE_COLUMNS . ',viewing_generation,previous_viewing_generation,autoplay_cancelled');
    }

    public function down(Schema $schema): void
    {
        $this->capture(self::CAPTURE_COLUMNS);
        $this->addSql('ALTER TABLE playback_commands DROP CONSTRAINT playback_commands_type_check');
        $this->addSql("ALTER TABLE playback_commands ADD CONSTRAINT playback_commands_type_check CHECK(type IN ('prepare','quiesce','start','stop','play','pause','seek','load','observe','volume','queue'))");
        $this->addSql('ALTER TABLE listening_sessions DROP viewing_generation, DROP previous_viewing_generation, DROP autoplay_cancelled');
        $this->addSql('DROP INDEX idx_playback_commands_pending_controls');
        $this->addSql("CREATE INDEX idx_playback_commands_pending_controls ON playback_commands (session_id, created_at) WHERE acknowledged_at IS NULL AND type IN ('play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue')");
    }
    private function capture(string $columns): void
    {
        // Statement transition tables compare the cancellation field even when a pending command pins the revision.
        $arguments = "'{" . $columns . "}', '{sessions}', '{user}'";
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_insert AFTER INSERT ON listening_sessions REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement({$arguments})");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_update AFTER UPDATE ON listening_sessions REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement({$arguments})");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_delete AFTER DELETE ON listening_sessions REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement({$arguments})");
    }

}
