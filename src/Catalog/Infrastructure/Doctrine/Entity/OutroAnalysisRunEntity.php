<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'catalog_outro_runs')]
#[ORM\Index(name: 'idx_catalog_outro_runs_season_id', columns: ['season_id'])]
#[ORM\Index(name: 'idx_catalog_outro_runs_due_at', columns: ['due_at'], options: ['where' => '(requested_generation > completed_generation)'])]
class OutroAnalysisRunEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    public Uuid $libraryId;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: TvSeasonEntity::class)]
    #[ORM\JoinColumn(name: 'season_id', nullable: false, onDelete: 'CASCADE')]
    public TvSeasonEntity $season;

    #[ORM\Column(type: 'bigint', options: ['default' => 1])]
    public int $requestedGeneration = 1;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    public int $activeGeneration = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    public int $completedGeneration = 0;

    #[ORM\Column(type: 'uuid', nullable: true)]
    public ?Uuid $leaseToken = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $leaseUntil = null;

    #[ORM\Column(type: 'datetime_immutable', options: ['default' => 'clock_timestamp()'], columnDefinition: 'TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()')]
    public \DateTimeImmutable $dueAt;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    public int $scratchBytes = 0;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    public array $progress = [];
}
