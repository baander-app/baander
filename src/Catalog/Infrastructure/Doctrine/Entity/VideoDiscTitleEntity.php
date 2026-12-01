<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/**
 * The unit of work only inserts a binding; its repository changes the revision with one statement
 * and reads plain rows, so no managed binding goes stale.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'video_disc_titles')]
#[ORM\UniqueConstraint(name: 'uniq_video_disc_titles_disc_backup_id_title_key', columns: ['disc_backup_id', 'title_key'])]
class VideoDiscTitleEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: VideoEntity::class)]
        #[ORM\JoinColumn(name: 'video_id', nullable: false, onDelete: 'CASCADE')]
        private VideoEntity $video,

        #[ORM\Column(type: 'uuid')]
        private Uuid $discBackupId,

        #[ORM\Column(type: 'text')]
        private string $titleKey,

        #[ORM\Column(type: 'text')]
        private string $sourceRevision,
    ) {
    }
}
