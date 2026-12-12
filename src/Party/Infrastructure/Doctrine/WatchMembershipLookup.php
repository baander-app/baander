<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

final readonly class WatchMembershipLookup implements WatchMembershipPortInterface
{
    public function __construct(private Connection $connection) {}

    public function isWatching(Uuid $memberId, Uuid $mediaId): bool
    {
        return $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM party_participants participant
            JOIN party_sessions session ON session.id = participant.session_id
            JOIN party_items item ON item.id = session.current_item_id
            WHERE participant.user_id = :member AND participant.left_at IS NULL
              AND session.ended_at IS NULL AND (item.video_id = :media OR item.song_id = :media)
            LIMIT 1
            SQL, ['member' => $memberId->toString(), 'media' => $mediaId->toString()]) !== false;
    }
}
