<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** Guarded compare-and-swap writes belong to SeriesSubtitlePreferenceRepository. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'member_series_subtitle_preferences')]
#[ORM\Index(name: 'idx_member_series_subtitle_preferences_series_id', columns: ['series_id'])]
class SeriesSubtitlePreferenceEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $userId;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $seriesId;

    #[ORM\Column(type: 'text')]
    private string $mode;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $language;

    #[ORM\Column(type: 'boolean', nullable: true)]
    private ?bool $forced;

    #[ORM\Column(type: 'boolean', nullable: true)]
    private ?bool $sdh;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $title;

    #[ORM\Column(type: 'integer')]
    private int $version;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;
}
