<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Activity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Deletes a row while a first play of a song is being stored, as another session's deletion does
 * that commits between the request's lookup and the insert's foreign key check. A trigger in the
 * test's transaction does it; the refused insert's savepoint brings the row back.
 */
final class DeletedWhilePlayed
{
    /** @param 'songs'|'users' $table */
    public static function arrange(Connection $connection, Uuid $song, string $table, Uuid $id): void
    {
        $connection->executeStatement(sprintf(
            <<<'SQL'
                CREATE FUNCTION delete_while_played() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    DELETE FROM %s WHERE id = '%s';
                    RETURN NEW;
                END
                $$
                SQL,
            $table,
            $id->toString(),
        ));
        $connection->executeStatement(sprintf(
            "CREATE TRIGGER delete_while_played BEFORE INSERT ON media_activities FOR EACH ROW WHEN (NEW.song_id = '%s') EXECUTE FUNCTION delete_while_played()",
            $song->toString(),
        ));
    }
}
