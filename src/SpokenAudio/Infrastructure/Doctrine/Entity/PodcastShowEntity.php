<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\PodcastShowState;
use App\SpokenAudio\Domain\Service\NameKey;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to libraries and images are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'podcast_shows')]
#[ORM\UniqueConstraint(name: 'uniq_podcast_shows_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_podcast_shows_library_id_folder', columns: ['library_id', 'folder'])]
#[ORM\Index(name: 'idx_podcast_shows_cover_image_id', columns: ['cover_image_id'])]
#[ORM\Index(name: 'idx_podcast_shows_title_id', columns: ['title', 'id'])]
class PodcastShowEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    /** Null while another show has the folder and the episodes of this one were not found elsewhere. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $folder;

    #[ORM\Column(type: 'text')]
    private string $title;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $author;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $feedUrl;

    /** @var array<string, string> what the files in the folder say */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $described;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $lockedFields;

    #[ORM\Column(type: 'boolean')]
    private bool $orderedByNumber;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $coverImageId;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $coverHash;

    /** The folded words that a search compares. */
    #[ORM\Column(type: 'text')]
    private string $searchKey;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(PodcastShowState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->libraryId = $state->libraryId;
        $this->folder = $state->folder;
        $this->title = (string) $state->facts->title;
        $this->author = $state->facts->author;
        $this->description = $state->facts->description;
        $this->feedUrl = $state->facts->feedUrl;
        $this->described = $state->described->toArray();
        $this->lockedFields = array_column($state->lockedFields, 'value');
        $this->orderedByNumber = $state->orderedByNumber;
        $this->coverImageId = $state->coverImageId;
        $this->coverHash = $state->coverHash;
        $this->searchKey = self::searchKey($state->facts);
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }

    public static function searchKey(ShowFacts $facts): string
    {
        return NameKey::ofBook([$facts->title], array_filter([$facts->author], is_string(...)));
    }
}
