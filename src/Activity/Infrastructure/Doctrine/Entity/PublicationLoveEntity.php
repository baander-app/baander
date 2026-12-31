<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's love of a magazine or newspaper title. Written only by DBAL statements (LoveStore), so
 * no instance is ever managed; the mapping keeps the table in schema comparison. Its title's or its
 * member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'publication_loves')]
#[ORM\Index(name: 'idx_publication_loves_user_id_loved_at_publication_id', columns: ['user_id', 'loved_at', 'publication_id'])]
class PublicationLoveEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'publication_id', type: 'uuid')]
    private Uuid $publicationId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'loved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lovedAt;
}
