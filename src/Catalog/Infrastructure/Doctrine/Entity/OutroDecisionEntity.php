<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'catalog_outro_decisions')]
#[ORM\Index(name: 'idx_catalog_outro_decisions_library_id_season_id', columns: ['library_id', 'season_id'])]
class OutroDecisionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $linkId;

    #[ORM\Column(type: 'uuid')]
    public Uuid $libraryId;

    #[ORM\Column(type: 'uuid')]
    public Uuid $seasonId;

    #[ORM\Column(type: 'text')]
    public string $fileHash;

    #[ORM\Column(type: 'text')]
    public string $evidenceVersion;

    #[ORM\Column(type: 'text')]
    public string $source;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $startMs = null;

    #[ORM\Column(type: 'text')]
    public string $evidenceHash;

    #[ORM\Column(type: 'bigint')]
    public int $generation;
}
