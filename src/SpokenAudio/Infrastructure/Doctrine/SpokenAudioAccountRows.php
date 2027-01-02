<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use Doctrine\DBAL\Connection;

/** The places of a member in audiobooks and episodes, and the choices for podcasts. */
final readonly class SpokenAudioAccountRows implements AccountDeletionPartInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        return new MemberRows($this->connection, 'listening_positions', order: 'audiobook_id, podcast_episode_id')->lockSome($userId, $most)
            ?? new MemberRows($this->connection, 'podcast_show_choices', 'show_id')->lockSome($userId, $most);
    }
}
