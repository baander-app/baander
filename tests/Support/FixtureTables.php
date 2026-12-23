<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Copies tables of the migrated public schema into the connection's empty fixture namespace. Building
 * a few tables this way costs a fraction of FinalSchemaBootstrap, which creates all of them.
 */
final class FixtureTables
{
    /**
     * Copies the tables with their checks, primary keys, unique constraints and indexes, except
     * PGroonga's, and the foreign keys between them. A foreign key to a table outside the list is left out.
     *
     * @param non-empty-list<string> $tables
     */
    public static function copy(Connection $connection, array $tables): void
    {
        foreach ($tables as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($connection, $table);
        }
        // The copied unique indexes carry the names of the constraints they serve.
        $keys = $connection->fetchAllAssociative(
            <<<'SQL'
                SELECT owner.relname AS owner, conname AS name, CASE contype WHEN 'p' THEN 'PRIMARY KEY' ELSE 'UNIQUE' END AS kind
                FROM pg_constraint key
                JOIN pg_class owner ON owner.oid = key.conrelid
                WHERE key.contype IN ('p', 'u') AND key.connamespace = CAST('public' AS regnamespace) AND owner.relname IN (:tables)
                ORDER BY owner.relname, conname
                SQL,
            ['tables' => $tables],
            ['tables' => ArrayParameterType::STRING],
        );
        foreach ($keys as $key) {
            $connection->executeStatement(sprintf('ALTER TABLE %1$s ADD CONSTRAINT %2$s %3$s USING INDEX %2$s', $key['owner'], $key['name'], $key['kind']));
        }
        $foreignKeys = $connection->fetchAllAssociative(
            <<<'SQL'
                SELECT child.relname AS child, conname AS name, pg_get_constraintdef(key.oid) AS definition
                FROM pg_constraint key
                JOIN pg_class child ON child.oid = key.conrelid
                JOIN pg_class parent ON parent.oid = key.confrelid
                WHERE key.contype = 'f' AND key.connamespace = CAST('public' AS regnamespace)
                    AND child.relname IN (:tables) AND parent.relname IN (:tables)
                ORDER BY child.relname, conname
                SQL,
            ['tables' => $tables],
            ['tables' => ArrayParameterType::STRING],
        );
        foreach ($foreignKeys as $key) {
            $definition = str_replace('REFERENCES public.', 'REFERENCES ', $key['definition']);
            $connection->executeStatement(sprintf('ALTER TABLE %s ADD CONSTRAINT %s %s', $key['child'], $key['name'], $definition));
        }
    }

    /**
     * Copies the tables' triggers whose names match the SQL pattern. Their functions stay the ones in
     * public, which resolve table names through the connection's search path.
     *
     * @param non-empty-list<string> $tables
     */
    public static function copyTriggers(Connection $connection, array $tables, string $pattern = '%'): void
    {
        $definitions = $connection->fetchFirstColumn(
            <<<'SQL'
                SELECT pg_get_triggerdef(trigger.oid)
                FROM pg_trigger trigger
                JOIN pg_class owner ON owner.oid = trigger.tgrelid
                WHERE NOT trigger.tgisinternal AND owner.relnamespace = CAST('public' AS regnamespace)
                    AND owner.relname IN (:tables) AND trigger.tgname LIKE :pattern
                ORDER BY owner.relname, trigger.tgname
                SQL,
            ['tables' => $tables, 'pattern' => $pattern],
            ['tables' => ArrayParameterType::STRING],
        );
        foreach ($definitions as $definition) {
            $connection->executeStatement(str_replace(' ON public.', ' ON ', $definition));
        }
    }
}
