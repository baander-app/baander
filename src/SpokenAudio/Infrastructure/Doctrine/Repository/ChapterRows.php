<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Repository;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** SQL because the unit of work would load and insert the chapters of a file one by one. */
final readonly class ChapterRows
{
    /** @param list<Chapter> $chapters */
    public static function insert(Connection $connection, string $table, string $ownerColumn, Uuid $owner, array $chapters): void
    {
        $connection->executeStatement(
            <<<SQL
                INSERT INTO {$table} ({$ownerColumn}, position, title, start_ms, end_ms)
                SELECT :owner, chapter.number, chapter.value ->> 'title', CAST(chapter.value ->> 'start' AS bigint), CAST(chapter.value ->> 'end' AS bigint)
                FROM jsonb_array_elements(CAST(:chapters AS jsonb)) WITH ORDINALITY AS chapter (value, number)
                SQL,
            ['owner' => $owner->toString(), 'chapters' => $chapters],
            ['chapters' => Types::JSON],
        );
    }

    /**
     * Gives files the lists of others, as these are before the first one changes: two files can trade theirs.
     *
     * @param array<string, string> $sources the ID of the file with the list, by that of the file that gets it
     */
    public static function copy(Connection $connection, string $table, string $ownerColumn, array $sources): void
    {
        $list = static fn (string $owner): string => "SELECT position, title, start_ms, end_ms FROM {$table} WHERE {$ownerColumn} = CAST(copied.{$owner} AS uuid)";
        /** @var array<string, string> $changed */
        $changed = $sources === [] ? [] : $connection->fetchAllKeyValue(
            <<<SQL
                SELECT copied.target, copied.source
                FROM jsonb_each_text(CAST(:copies AS jsonb)) AS copied (target, source)
                WHERE EXISTS ({$list('source')} EXCEPT {$list('target')}) OR EXISTS ({$list('target')} EXCEPT {$list('source')})
                SQL,
            ['copies' => $sources],
            ['copies' => Types::JSON],
        );
        if ($changed === []) {
            return;
        }
        // Negative places keep the new list apart from the old one.
        $connection->executeStatement(
            <<<SQL
                INSERT INTO {$table} ({$ownerColumn}, position, title, start_ms, end_ms)
                SELECT CAST(copied.target AS uuid), -chapter.position, chapter.title, chapter.start_ms, chapter.end_ms
                FROM jsonb_each_text(CAST(:copies AS jsonb)) AS copied (target, source)
                JOIN {$table} chapter ON chapter.{$ownerColumn} = CAST(copied.source AS uuid)
                SQL,
            ['copies' => $changed],
            ['copies' => Types::JSON],
        );
        foreach ([
            "DELETE FROM {$table} WHERE {$ownerColumn} IN (:targets) AND position > 0",
            "UPDATE {$table} SET position = -position WHERE {$ownerColumn} IN (:targets)",
        ] as $statement) {
            $connection->executeStatement($statement, ['targets' => array_keys($changed)], ['targets' => ArrayParameterType::STRING]);
        }
    }
}
