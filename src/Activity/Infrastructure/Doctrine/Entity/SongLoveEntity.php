<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's love of a song. Written only by DBAL statements (LoveStore and the merge adapters), so
 * no instance is ever managed; the mapping keeps the table in schema comparison. Its song's or its
 * member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'song_loves')]
#[ORM\Index(name: 'idx_song_loves_user_id_loved_at_song_id', columns: ['user_id', 'loved_at', 'song_id'])]
class SongLoveEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'song_id', type: 'uuid')]
    private Uuid $songId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'loved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lovedAt;
}
