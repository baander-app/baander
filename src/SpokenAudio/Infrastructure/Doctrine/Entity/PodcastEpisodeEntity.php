<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Service\NameKey;
use App\SpokenAudio\Domain\Service\NameReading;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to shows, libraries and images are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_episodes')]
#[ORM\UniqueConstraint(name: 'uniq_podcast_episodes_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_podcast_episodes_library_id_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'idx_podcast_episodes_show_id_published_at', columns: ['show_id', 'published_at'])]
#[ORM\Index(name: 'idx_podcast_episodes_library_id_hash', columns: ['library_id', 'hash'])]
#[ORM\Index(name: 'idx_podcast_episodes_library_id_audio_hash', columns: ['library_id', 'audio_hash'])]
#[ORM\Index(name: 'idx_podcast_episodes_cover_image_id', columns: ['cover_image_id'])]
#[ORM\Index(name: 'idx_podcast_episodes_published_at_id', columns: ['published_at', 'id'])]
class PodcastEpisodeEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $showId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    /** Null when another file took its path, and where its contents went is not known. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $path;

    #[ORM\Column(type: 'text')]
    private string $relativePath;

    #[ORM\Column(type: 'text')]
    private string $hash;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $audioHash;

    #[ORM\Column(type: 'bigint')]
    private int $size;

    #[ORM\Column(type: 'text')]
    private string $condition;

    #[ORM\Column(type: 'bigint')]
    private int $lengthMs;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $codec;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $streamIndex;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $channels;

    /** Digest of the picture in the file. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $embeddedCoverHash;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $tags;

    #[ORM\Column(type: 'text')]
    private string $title;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $publishedAt;

    /** The day as the source states it, whatever the time zone. */
    #[ORM\Column(type: 'date_immutable')]
    private DateTimeImmutable $publishedOn;

    #[ORM\Column(type: 'text')]
    private string $dateSource;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $season;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $number;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $guid;

    /** @var array<string, mixed> what the files beside the episode say */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $described;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $lockedFields;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $coverImageId;

    /** Digest of the picture beside the file, or else of the one in it. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $coverHash;

    /** The folded words that a search compares. */
    #[ORM\Column(type: 'text')]
    private string $searchKey;

    /** Orders the paths of a show by their bytes as a person would. */
    #[ORM\Column(type: 'text')]
    private string $sortKey;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(PodcastEpisode $episode)
    {
        $state = $episode->getState();
        $date = $episode->getDate();
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->showId = $state->showId;
        $this->libraryId = $state->libraryId;
        $this->path = $state->path;
        $this->relativePath = $state->relativePath;
        $this->hash = $state->hash;
        $this->audioHash = $state->contents->audioHash;
        $this->size = $state->size;
        $this->condition = $state->contents->condition->value;
        $this->lengthMs = $state->contents->length;
        $this->codec = $state->contents->codec;
        $this->streamIndex = $state->contents->streamIndex;
        $this->channels = $state->contents->channels;
        $this->embeddedCoverHash = $state->embeddedCoverHash;
        $this->tags = $state->contents->tags->toArray();
        $this->title = (string) $state->facts->title;
        $this->publishedAt = $date->at;
        $this->publishedOn = new DateTimeImmutable($date->day);
        $this->dateSource = $date->source->value;
        $this->season = $state->facts->season;
        $this->number = $state->facts->number;
        $this->description = $state->facts->description;
        $this->guid = $state->facts->guid;
        $this->described = $state->described->toArray();
        $this->lockedFields = array_column($state->lockedFields, 'value');
        $this->coverImageId = $state->coverImageId;
        $this->coverHash = $state->coverHash;
        $this->searchKey = self::searchKey($state->facts);
        $this->sortKey = self::sortKey($state->relativePath);
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }

    public static function searchKey(EpisodeFacts $facts): string
    {
        return NameKey::words((string) $facts->title);
    }

    /** The key ends the name of a folder with a NUL, which the database takes in no text. */
    public static function sortKey(string $relativePath): string
    {
        return strtr(NameReading::sortKey($relativePath), "\0\1", "\1\2");
    }
}
