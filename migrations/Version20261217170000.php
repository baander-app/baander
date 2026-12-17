<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217170000 extends AbstractMigration
{
    private const array ITEM_TABLES = ['song' => 'songs', 'album' => 'albums', 'artist' => 'artists'];

    public function getDescription(): string
    {
        return 'Make members\' favorites of songs, albums and artists loves of those items, and drop user_favorites.';
    }

    public function up(Schema $schema): void
    {
        // ACCESS EXCLUSIVE on the favorites and the three love tables until the commit: no love
        // write meets the copy's inserts, and nothing reads favorites while the table goes. Fail
        // rather than queue behind a running writer, and run the migration again.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('LOCK TABLE user_favorites, song_loves, album_loves, artist_loves IN ACCESS EXCLUSIVE MODE');

        $this->addSql('CREATE TEMPORARY TABLE favorites_to_love_counts (kind text NOT NULL, count bigint NOT NULL) ON COMMIT DROP');
        // A favorite names its item by public ID. One the member already loves keeps the earlier
        // of the two times. The unique keys on (user_id, entity_type, entity_public_id) and on each
        // item's public ID leave at most one favorite per love row, so no row is updated twice.
        foreach (self::ITEM_TABLES as $kind => $table) {
            $this->addSql(<<<SQL
                WITH copied AS (
                    INSERT INTO {$kind}_loves ({$kind}_id, user_id, loved_at)
                    SELECT item.id, favorite.user_id, favorite.created_at
                    FROM user_favorites favorite
                    JOIN {$table} item ON item.public_id = favorite.entity_public_id
                    WHERE favorite.entity_type = '{$kind}'
                    ON CONFLICT ({$kind}_id, user_id) DO UPDATE SET loved_at = LEAST({$kind}_loves.loved_at, EXCLUDED.loved_at)
                    RETURNING 1
                )
                INSERT INTO pg_temp.favorites_to_love_counts (kind, count) SELECT '{$kind}', count(*) FROM copied
                SQL);
        }
        // No foreign key held a favorite to its item, so a deleted item left its favorites behind.
        $this->addSql(<<<'SQL'
            INSERT INTO pg_temp.favorites_to_love_counts (kind, count)
            SELECT 'dropped', count(*) FROM user_favorites favorite
            WHERE NOT CASE favorite.entity_type
                WHEN 'song' THEN EXISTS (SELECT FROM songs WHERE public_id = favorite.entity_public_id)
                WHEN 'album' THEN EXISTS (SELECT FROM albums WHERE public_id = favorite.entity_public_id)
                WHEN 'artist' THEN EXISTS (SELECT FROM artists WHERE public_id = favorite.entity_public_id)
                ELSE false
            END
            SQL);

        $this->addSql('DROP TABLE user_favorites');
    }

    /** Reports how many favorites of each kind became loves and how many were dropped. */
    public function postUp(Schema $schema): void
    {
        // A dry run plans the statements without running them, so it created no counts.
        if ($this->connection->fetchOne("SELECT to_regclass('pg_temp.favorites_to_love_counts')") === null) {
            return;
        }
        $counts = array_map(intval(...), $this->connection->fetchAllKeyValue('SELECT kind, count FROM pg_temp.favorites_to_love_counts'));
        $this->write(sprintf(
            'Favorites kept: %s, %s, %s',
            self::counted($counts['song'], 'song'),
            self::counted($counts['album'], 'album'),
            self::counted($counts['artist'], 'artist'),
        ));
        $this->write(sprintf('Favorites dropped because their song, album or artist no longer exists: %d', $counts['dropped']));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Favorites are loves now, and user_favorites is gone.');
    }

    private static function counted(int $count, string $noun): string
    {
        return $count . ' ' . $noun . ($count === 1 ? '' : 's');
    }
}
