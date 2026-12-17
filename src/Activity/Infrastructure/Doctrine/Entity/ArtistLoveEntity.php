<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's love of an artist. Written only by DBAL statements (LoveStore and the merge adapters), so
 * no instance is ever managed; the mapping keeps the table in schema comparison. Its artist's or its
 * member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'artist_loves')]
#[ORM\Index(name: 'idx_artist_loves_user_id_loved_at_artist_id', columns: ['user_id', 'loved_at', 'artist_id'])]
class ArtistLoveEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'artist_id', type: 'uuid')]
    private Uuid $artistId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'loved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lovedAt;
}
