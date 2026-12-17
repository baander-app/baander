<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine\Entity;

use App\Download\Domain\Model\DownloadPresetState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to users and devices are declared by DownloadForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'download_presets')]
#[ORM\UniqueConstraint(name: 'uniq_download_presets_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_download_presets_user_id_device_public_id_name', columns: ['user_id', 'device_public_id', 'name'])]
#[ORM\UniqueConstraint(name: 'uniq_download_presets_user_id_device_public_id', columns: ['user_id', 'device_public_id'], options: ['where' => 'is_default'])]
class DownloadPresetEntity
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

    #[ORM\Column(type: 'text')]
    private string $name;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $choices;

    #[ORM\Column(type: 'boolean')]
    private bool $isDefault;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(DownloadPresetState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->userId = $state->userId;
        $this->devicePublicId = $state->devicePublicId->toString();
        $this->name = $state->name;
        $this->choices = $state->choices->toArray();
        $this->isDefault = $state->isDefault;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
