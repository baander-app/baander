<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** A chapter as its file or the cue sheet beside it lists it. The foreign key to files is declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audiobook_chapters')]
class AudiobookChapterEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $fileId,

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
