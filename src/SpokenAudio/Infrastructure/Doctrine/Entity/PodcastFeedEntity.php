<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The feed of a show. Written by PodcastFeedStore. The foreign keys are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_feeds')]
#[ORM\UniqueConstraint(name: 'uniq_podcast_feeds_library_id_address_digest', columns: ['library_id', 'address_digest'])]
#[ORM\Index(name: 'idx_podcast_feeds_next_read_at', columns: ['next_read_at'])]
#[ORM\Index(name: 'idx_podcast_feeds_added_by', columns: ['added_by'])]
class PodcastFeedEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $showId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $libraryId,

        /** It can hold the key of a subscriber. */
        #[ORM\Column(type: 'text')]
        private string $address,

        #[ORM\Column(type: 'text')]
        private string $addressDigest,

        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $addedBy,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $picture,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $etag,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $modified,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $readAt,

        /** Null for a feed that is asked no more. */
        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $nextReadAt,

        #[ORM\Column(type: 'integer', options: ['default' => 0])]
        private int $failures,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $failingSince,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $failure,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,
    ) {}
}
