<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** Written by ListeningPositionStore. The foreign keys are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'listening_positions')]
#[ORM\UniqueConstraint(name: 'uniq_listening_positions_user_id_audiobook_id', columns: ['user_id', 'audiobook_id'])]
#[ORM\UniqueConstraint(name: 'uniq_listening_positions_user_id_podcast_episode_id', columns: ['user_id', 'podcast_episode_id'])]
#[ORM\Index(name: 'idx_listening_positions_audiobook_id', columns: ['audiobook_id'])]
#[ORM\Index(name: 'idx_listening_positions_podcast_episode_id', columns: ['podcast_episode_id'])]
#[ORM\Index(name: 'idx_listening_positions_audiobook_file_id', columns: ['audiobook_file_id'])]
class ListeningPositionEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,

        /** Null for a position in an episode. */
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $audiobookId,

        /** Null for a position in a book. */
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $podcastEpisodeId,

        /** Null for an episode, when the book was not started or is finished, and when the file was deleted. */
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $audiobookFileId,

        #[ORM\Column(type: 'bigint', nullable: true)]
        private ?int $offsetMs,

        /** The time in the item when the row was written. It serves when the file does not play. */
        #[ORM\Column(type: 'bigint', nullable: true)]
        private ?int $timeMs,

        /** When the member's device reported this state; an older report changes nothing. */
        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $observedAt,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $finishedAt,

        /** In hundredths; null follows the member's default, or the show for an episode. */
        #[ORM\Column(type: 'smallint', nullable: true)]
        private ?int $speed,
    ) {}
}
