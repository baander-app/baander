<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the parties whose queue has one of the titles, in ID order, as an account deletion locks those of its
 * member: a turn holds its party, changes items and adds others, whose foreign keys take the songs and videos.
 *
 * SQL because DQL has no FOR NO KEY UPDATE, which waits for a turn and passes the start of a transcode.
 */
final readonly class PartyTitleHoldersLock implements TitleHoldersLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockHolders(DeletedTitles $titles): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock the parties of a title inside the transaction that deletes it.');
        }
        if ($titles->songs === [] && $titles->videos === []) {
            return;
        }

        $ids = static fn (array $titles): array => array_map(static fn (Uuid $title): string => $title->toString(), $titles);
        $this->connection->executeQuery(
            <<<'SQL'
                SELECT party.id FROM party_sessions party
                WHERE party.id IN (SELECT item.session_id FROM party_items item WHERE item.song_id IN (:songs) OR item.video_id IN (:videos))
                ORDER BY party.id
                FOR NO KEY UPDATE OF party
                SQL,
            ['songs' => $ids($titles->songs), 'videos' => $ids($titles->videos)],
            ['songs' => ArrayParameterType::STRING, 'videos' => ArrayParameterType::STRING],
        )->free();
    }
}
