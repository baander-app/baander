<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** A chapter of an episode as its file lists it. The foreign key to episodes is declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_chapters')]
class PodcastChapterEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $episodeId,

        /** Counted from 1 in the file. */
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private int $position,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $title,

        #[ORM\Column(type: 'bigint')]
        private int $startMs,

        #[ORM\Column(type: 'bigint')]
        private int $endMs,
    ) {}
}
