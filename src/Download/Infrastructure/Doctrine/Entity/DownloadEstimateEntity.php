<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine\Entity;

use App\Download\Domain\Model\DownloadEstimateState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Inserted through the unit of work and changed only by DownloadEstimateRepository's fenced
 * statements, so no instance stays managed. The foreign key to users is declared by
 * DownloadForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'download_estimates')]
#[ORM\UniqueConstraint(name: 'uniq_download_estimates_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_download_estimates_user_id_cache_key', columns: ['user_id', 'cache_key'])]
class DownloadEstimateEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'text')]
    private string $cacheKey;

    #[ORM\Column(type: 'text')]
    private string $state;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reason;

    /** @var ?array<string, mixed> */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $result;

    #[ORM\Column(type: 'integer')]
    private int $generation;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $leaseHolder;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $leaseExpiresAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(DownloadEstimateState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->userId = $state->userId;
        $this->cacheKey = $state->cacheKey;
        $this->state = $state->state->value;
        $this->reason = $state->reason?->value;
        $this->result = $state->result?->toArray();
        $this->generation = $state->generation;
        $this->leaseHolder = $state->leaseHolder;
        $this->leaseExpiresAt = $state->leaseExpiresAt;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
