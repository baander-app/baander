<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's love of an album. Written only by DBAL statements (LoveStore and the merge adapters), so
 * no instance is ever managed; the mapping keeps the table in schema comparison. Its album's or its
 * member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'album_loves')]
#[ORM\Index(name: 'idx_album_loves_user_id_loved_at_album_id', columns: ['user_id', 'loved_at', 'album_id'])]
class AlbumLoveEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'album_id', type: 'uuid')]
    private Uuid $albumId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'loved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lovedAt;
}
