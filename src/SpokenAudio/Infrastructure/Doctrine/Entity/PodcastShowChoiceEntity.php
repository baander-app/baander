<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** How a member hears a show. Written by ShowChoiceStore. The foreign keys are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_show_choices')]
#[ORM\Index(name: 'idx_podcast_show_choices_show_id', columns: ['show_id'])]
class PodcastShowChoiceEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $userId,

        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $showId,

        #[ORM\Column(type: 'boolean')]
        private bool $oldestFirst,

        /** In hundredths; null follows the member's default. */
        #[ORM\Column(type: 'smallint', nullable: true)]
        private ?int $speed,

        /** Whether the member is told about new episodes. */
        #[ORM\Column(type: 'boolean', options: ['default' => false])]
        private bool $notify,
    ) {}
}
