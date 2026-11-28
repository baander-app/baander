<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Shared\Domain\Model\Uuid;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'catalog_outro_windows')]
class OutroAnalysisWindowEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $libraryId;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $seasonId;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    public int $generation;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    public string $windowKey;

    /** @var resource|string */
    #[ORM\Column(type: 'blob')]
    public mixed $words;
}
