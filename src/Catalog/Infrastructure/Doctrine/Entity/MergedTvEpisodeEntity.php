<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\Mapping as ORM;

/** The public ID of an episode that was merged away. A player that opened the episode before goes on reporting under it. */
#[ORM\Entity]
#[ORM\Table(name: 'merged_tv_episodes')]
#[ORM\Index(name: 'idx_merged_tv_episodes_episode_id', columns: ['episode_id'])]
class MergedTvEpisodeEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'public_id')]
        public PublicId $publicId,
        #[ORM\ManyToOne(targetEntity: TvEpisodeEntity::class)]
        #[ORM\JoinColumn(name: 'episode_id', nullable: false, onDelete: 'CASCADE')]
        public TvEpisodeEntity $episode,
    ) {
    }
}
