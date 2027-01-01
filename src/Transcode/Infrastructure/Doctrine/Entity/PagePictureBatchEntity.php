<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The schema of page_picture_batches, which PagePictureBatches reads and writes with SQL. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'page_picture_batches')]
final class PagePictureBatchEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'batch_key', type: 'text')]
    private string $batchKey;

    #[ORM\Column(name: 'source_path', type: 'text')]
    private string $sourcePath;

    #[ORM\Column(name: 'source_key', type: 'text')]
    private string $sourceKey;

    #[ORM\Column(name: 'source_size', type: 'bigint')]
    private int $sourceSize;

    #[ORM\Column(name: 'source_modified_at', type: 'bigint')]
    private int $sourceModifiedAt;

    /** Null for a batch that reads the words of its pages or prepares a book; the key tells them apart. */
    #[ORM\Column(name: 'width', type: 'integer', nullable: true)]
    private ?int $width;

    #[ORM\Column(name: 'first_page', type: 'integer')]
    private int $firstPage;

    #[ORM\Column(name: 'last_page', type: 'integer')]
    private int $lastPage;

    /**
     * The requests that wait for a page of the batch, each with the epoch seconds of its last mark; null while none ever did.
     *
     * @var list<array{token: string, page: int, at: float}>|null
     */
    #[ORM\Column(name: 'waiting', type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $waiting;

    #[ORM\Column(name: 'state', type: 'text')]
    private string $state;

    #[ORM\Column(name: 'outcome', type: 'text', nullable: true)]
    private ?string $outcome;

    #[ORM\Column(name: 'generation', type: 'integer')]
    private int $generation;

    /** The claims in a row whose workers died. */
    #[ORM\Column(name: 'lost_claims', type: 'integer', options: ['default' => 0])]
    private int $lostClaims;

    #[ORM\Column(name: 'worker_namespace', type: 'text', nullable: true)]
    private ?string $workerNamespace;

    #[ORM\Column(name: 'worker_boot_id', type: 'text', nullable: true)]
    private ?string $workerBootId;

    #[ORM\Column(name: 'worker_id', type: 'text', nullable: true)]
    private ?string $workerId;

    #[ORM\Column(name: 'worker_launch_generation', type: 'bigint', nullable: true)]
    private ?int $workerLaunchGeneration;

    #[ORM\Column(name: 'worker_lease_epoch', type: 'bigint', nullable: true)]
    private ?int $workerLeaseEpoch;

    #[ORM\Column(name: 'claim_token', type: 'text', nullable: true)]
    private ?string $claimToken;

    #[ORM\Column(name: 'lease_expires_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $leaseExpiresAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;
}
