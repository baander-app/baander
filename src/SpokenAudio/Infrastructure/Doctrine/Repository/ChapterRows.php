<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Repository;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** SQL because the unit of work would insert the chapters of a file one statement each. */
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
}
