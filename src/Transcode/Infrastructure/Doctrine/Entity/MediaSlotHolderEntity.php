<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/**
 * The schema of media_slot_holders, which the media worker writes with SQL and the session share
 * store reads; nothing loads it. chk_media_slot_holders_holder_kind allows the kinds the worker
 * launches: video, audio, disc-menu, download and page.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'media_slot_holders')]
#[ORM\UniqueConstraint(name: 'uniq_media_slot_holders_namespace_client_id', columns: ['namespace', 'client_id'], options: ['where' => '(client_id IS NOT NULL)'])]
final class MediaSlotHolderEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'namespace', type: 'text')]
    private string $namespace;

    #[ORM\Id]
    #[ORM\Column(name: 'boot_id', type: 'text')]
    private string $bootId;

    #[ORM\Column(name: 'worker_id', type: 'text')]
    private string $workerId;

    #[ORM\Id]
    #[ORM\Column(name: 'launch_generation', type: 'bigint')]
    private int $launchGeneration;

    #[ORM\Column(name: 'lease_epoch', type: 'bigint')]
    private int $leaseEpoch;

    #[ORM\Id]
    #[ORM\Column(name: 'holder_kind', type: 'text')]
    private string $holderKind;

    #[ORM\Id]
    #[ORM\Column(name: 'holder_key', type: 'text')]
    private string $holderKey;

    #[ORM\Column(name: 'session_id', type: 'uuid', nullable: true)]
    private ?Uuid $sessionId;

    #[ORM\Column(name: 'client_id', type: 'text', nullable: true)]
    private ?string $clientId;

    #[ORM\Column(name: 'client_generation', type: 'bigint', nullable: true)]
    private ?int $clientGeneration;

    #[ORM\Column(name: 'launched_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $launchedAt;
}
