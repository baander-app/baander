<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217130000 extends AbstractMigration
{
    private const string CAPTURED_COLUMNS = 'id,public_id,user_id,activity_type,song_id,album_id,artist_id,movie_id,play_count,last_played_at,last_platform,last_player,created_at';

    public function getDescription(): string
    {
        return 'Move members\' loves of songs and movies out of play history into the love tables, remove the rows that held only a love, and drop media_activities.love.';
    }

    public function up(Schema $schema): void
    {
        // ACCESS EXCLUSIVE on the play history and the two love tables until the commit: plays,
        // history pages and love writes wait for the move. Fail rather than queue behind a running
        // writer, and run the migration again.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('LOCK TABLE media_activities, song_loves, movie_loves IN ACCESS EXCLUSIVE MODE');

        // The move changes no member's loves or plays, so it publishes nothing: the capture
        // triggers are off until the move is done. Those of media_activities come back with the
        // column list that no longer names love.
        foreach (['before', 'insert'] as $trigger) {
            $this->addSql("DROP TRIGGER query_capture_{$trigger} ON media_activities");
        }
        foreach (['song_loves', 'movie_loves'] as $table) {
            foreach (['insert', 'update', 'delete'] as $operation) {
                $this->addSql("ALTER TABLE {$table} DISABLE TRIGGER query_capture_{$operation}");
            }
        }

        $this->addSql('CREATE TEMPORARY TABLE love_from_play_history_counts (kind text NOT NULL, count bigint NOT NULL) ON COMMIT DROP');
        // A member may hold several loved rows of one item; no key keeps one row per member and
        // item. The love takes the latest change among them, the order the movie favorites showed.
        foreach (['song', 'movie'] as $kind) {
            $this->addSql(<<<SQL
                WITH copied AS (
                    INSERT INTO {$kind}_loves ({$kind}_id, user_id, loved_at)
                    SELECT {$kind}_id, user_id, max(updated_at) FROM media_activities
                    WHERE love AND {$kind}_id IS NOT NULL
                    GROUP BY {$kind}_id, user_id
                    RETURNING 1
                )
                INSERT INTO pg_temp.love_from_play_history_counts (kind, count) SELECT '{$kind}', count(*) FROM copied
                SQL);
        }
        // A deleted song or movie set the row's reference to NULL: its love loves nothing any more.
        $this->addSql("INSERT INTO pg_temp.love_from_play_history_counts (kind, count) SELECT 'dropped', count(*) FROM media_activities WHERE love AND song_id IS NULL AND movie_id IS NULL");

        // A row typed as a love without a play held nothing but the love. One that was played
        // afterwards, a movie loved before its first play, is a play.
        $this->addSql("DELETE FROM media_activities WHERE activity_type = 'love' AND last_played_at IS NULL AND coalesce(play_count, 0) = 0");
        $this->addSql("UPDATE media_activities SET activity_type = 'play' WHERE activity_type = 'love'");
        $this->addSql('ALTER TABLE media_activities DROP COLUMN love');

        $columns = self::CAPTURED_COLUMNS;
        $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON media_activities FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{activity,recommendations,admin-metadata}', '{user}')");
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON media_activities FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{activity,recommendations,admin-metadata}', '{user}')");
        foreach (['song_loves', 'movie_loves'] as $table) {
            foreach (['insert', 'update', 'delete'] as $operation) {
                $this->addSql("ALTER TABLE {$table} ENABLE TRIGGER query_capture_{$operation}");
            }
        }
    }

    /** Reports how many favorites of each kind the move kept and how many it dropped. */
    public function postUp(Schema $schema): void
    {
        // A dry run plans the statements without running them, so it created no counts.
        if ($this->connection->fetchOne("SELECT to_regclass('pg_temp.love_from_play_history_counts')") === null) {
            return;
        }
        $counts = array_map(intval(...), $this->connection->fetchAllKeyValue('SELECT kind, count FROM pg_temp.love_from_play_history_counts'));
        $this->write(sprintf(
            'Play history favorites kept: %d %s, %d %s',
            $counts['song'],
            $counts['song'] === 1 ? 'song' : 'songs',
            $counts['movie'],
            $counts['movie'] === 1 ? 'movie' : 'movies',
        ));
        $this->write(sprintf('Play history favorites dropped because their song or movie no longer exists: %d', $counts['dropped']));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Play history no longer holds loves, and the rows that held only a love are gone.');
    }
}
