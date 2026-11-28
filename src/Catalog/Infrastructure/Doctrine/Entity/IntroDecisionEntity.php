<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'catalog_intro_decisions')]
#[ORM\UniqueConstraint(name: 'uniq_catalog_intro_decisions_link_id_segment_type', columns: ['link_id', 'segment_type'])]
class IntroDecisionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $id;

    #[ORM\Column(type: 'uuid')]
    public Uuid $linkId;

    #[ORM\Column(type: 'text')]
    public string $segmentType;

    #[ORM\Column(type: 'text')]
    public string $fileHash;

    #[ORM\Column(type: 'text')]
    public string $evidenceVersion;

    #[ORM\Column(type: 'text')]
    public string $source;

    #[ORM\Column(type: 'text')]
    public string $outcome;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $startMs = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $endMs = null;
}
