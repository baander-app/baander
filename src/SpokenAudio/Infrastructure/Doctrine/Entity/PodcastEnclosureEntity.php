<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * The file of an episode as its feed names it, and how far the server is with it. Written by the stores of feeds and of
 * their files. The foreign keys are declared by SpokenAudioForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_enclosures')]
#[ORM\UniqueConstraint(name: 'uniq_podcast_enclosures_show_id_key', columns: ['show_id', 'key'])]
#[ORM\Index(name: 'idx_podcast_enclosures_kept_at', columns: ['kept_at'], options: ['where' => "(state = 'kept'::text)"])]
#[ORM\Index(name: 'idx_podcast_enclosures_turned_at', columns: ['is_wanted', 'turned_at'], options: ['where' => "(state = ANY (ARRAY['asked'::text, 'fetching'::text]))"])]
class PodcastEnclosureEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $episodeId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $showId,

        /** The digest of the ID that the feed gives the episode, or else of the address of its file. */
        #[ORM\Column(type: 'text')]
        private string $key,

        /** It can hold the key of a subscriber. */
        #[ORM\Column(type: 'text')]
        private string $address,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $type,

        #[ORM\Column(type: 'bigint', nullable: true)]
        private ?int $size,

        #[ORM\Column(type: 'text', options: ['default' => 'none'])]
        private string $state,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $askedAt,

        /** Whether a member asked for it, and not the server that fetches the newest ones ahead. */
        #[ORM\Column(type: 'boolean', options: ['default' => false])]
        private bool $isWanted,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $turnedAt,

        #[ORM\Column(type: 'integer', options: ['default' => 0])]
        private int $attempts,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $failure,

        /** @var array{url: string, etag: ?string, modified: ?string}|null the file of which the server holds a part */
        #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
        private ?array $part,

        #[ORM\Column(type: 'bigint', options: ['default' => 0])]
        private int $partBytes,

        /** The publisher's server sends no parts, so the file has to come in one go. */
        #[ORM\Column(type: 'boolean', options: ['default' => false])]
        private bool $isUndivided,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $keptAt,
    ) {}
}
