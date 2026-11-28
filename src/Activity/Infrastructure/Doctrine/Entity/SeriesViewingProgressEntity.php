<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'series_viewing_progress')]
#[ORM\UniqueConstraint(name: 'uniq_series_viewing_progress_user_id_series_id', columns: ['user_id', 'series_id'])]
#[ORM\Index(name: 'idx_series_viewing_progress_series_id', columns: ['series_id'])]
#[ORM\Index(name: 'idx_series_viewing_progress_completed_episode_id', columns: ['completed_episode_id'])]
#[ORM\Index(name: 'idx_series_viewing_progress_user_id_last_played_at', columns: ['user_id', 'last_played_at'])]
class SeriesViewingProgressEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $seriesId;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $lastPlayedAt;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $completedEpisodeId;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $completedAt;
}
