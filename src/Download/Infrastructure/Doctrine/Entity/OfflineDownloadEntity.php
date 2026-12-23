<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine\Entity;

use App\Download\Domain\Model\OfflineDownloadState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Inserted through the unit of work and changed only by OfflineDownloadRepository's fenced
 * statements, so no instance stays managed. The foreign keys to users, devices and videos are
 * declared by DownloadForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'offline_downloads')]
#[ORM\UniqueConstraint(name: 'uniq_offline_downloads_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_offline_downloads_user_id_request_id', columns: ['user_id', 'request_id'])]
#[ORM\Index(name: 'idx_offline_downloads_device_public_id_user_id', columns: ['device_public_id', 'user_id'])]
#[ORM\Index(name: 'idx_offline_downloads_video_id', columns: ['video_id'])]
// The predicates are written as PostgreSQL reports them.
#[ORM\Index(name: 'idx_offline_downloads_state_queued_at_id', columns: ['state', 'queued_at', 'id'], options: ['where' => "(state = ANY (ARRAY['queued'::text, 'paused'::text]))"])]
#[ORM\Index(name: 'idx_offline_downloads_purge_after', columns: ['purge_after'], options: ['where' => "(state = 'fetched'::text)"])]
#[ORM\Index(name: 'idx_offline_downloads_ready_at', columns: ['ready_at'], options: ['where' => "(state = 'ready'::text)"])]
#[ORM\Index(
    name: 'idx_offline_downloads_state_reason_reserved_bytes_file_bytes',
    columns: ['state', 'reason', 'reserved_bytes', 'file_bytes'],
    options: ['where' => "(((selection ->> 'original'::text) = 'false'::text) AND (state = ANY (ARRAY['queued'::text, 'preparing'::text, 'paused'::text, 'ready'::text, 'fetched'::text])))"],
)]
#[ORM\Index(name: 'idx_offline_downloads_queued_at_id', columns: ['queued_at', 'id'], options: ['where' => "((state = 'queued'::text) AND (reason = 'storage'::text))"])]
#[ORM\Index(name: 'idx_offline_downloads_lease_expires_at', columns: ['lease_expires_at'], options: ['where' => "(state = 'preparing'::text)"])]
class OfflineDownloadEntity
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
    private string $devicePublicId;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $videoId;

    #[ORM\Column(type: 'text')]
    private string $state;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $stage;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reason;

    #[ORM\Column(type: 'integer')]
    private int $progressPercent;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $selection;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $deviceCapabilities;

    /** @var ?array<string, mixed> */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $encoderPin;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $sourcePin;

    #[ORM\Column(type: 'text')]
    private string $requestId;

    /** @var ?array<string, mixed> */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $estimate;

    #[ORM\Column(type: 'integer')]
    private int $generation;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $leaseHolder;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $leaseExpiresAt;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $lapsedLeases;

    #[ORM\Column(type: 'integer')]
    private int $transferGeneration;

    #[ORM\Column(type: 'bigint')]
    private int $reservedBytes;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $fileBytes;

    #[ORM\Column(name: 'sha256', type: 'text', nullable: true)]
    private ?string $sha256;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $queuedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $readyAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $fetchedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $purgeAfter;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(OfflineDownloadState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->userId = $state->userId;
        $this->devicePublicId = $state->devicePublicId->toString();
        $this->videoId = $state->videoId;
        $this->state = $state->state->value;
        $this->stage = $state->stage?->value;
        $this->reason = $state->reason?->value;
        $this->progressPercent = $state->progressPercent;
        $this->selection = $state->selection->toArray();
        $this->deviceCapabilities = $state->deviceCapabilities;
        $this->encoderPin = $state->encoderPin?->toArray();
        $this->sourcePin = $state->sourcePin->toArray();
        $this->requestId = $state->requestId;
        $this->estimate = $state->estimate?->toArray();
        $this->generation = $state->generation;
        $this->leaseHolder = $state->leaseHolder;
        $this->leaseExpiresAt = $state->leaseExpiresAt;
        $this->lapsedLeases = 0;
        $this->transferGeneration = $state->transferGeneration;
        $this->reservedBytes = $state->reservedBytes;
        $this->fileBytes = $state->fileBytes;
        $this->sha256 = $state->sha256;
        $this->queuedAt = $state->queuedAt;
        $this->readyAt = $state->readyAt;
        $this->fetchedAt = $state->fetchedAt;
        $this->purgeAfter = $state->purgeAfter;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
