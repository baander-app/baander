<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\AudiobookState;
use App\SpokenAudio\Domain\Service\NameKey;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to libraries and images are declared by SpokenAudioForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audiobooks')]
#[ORM\UniqueConstraint(name: 'uniq_audiobooks_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_audiobooks_library_id', columns: ['library_id'])]
#[ORM\Index(name: 'idx_audiobooks_cover_image_id', columns: ['cover_image_id'])]
#[ORM\Index(name: 'idx_audiobooks_title_id', columns: ['title', 'id'])]
class AudiobookEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    #[ORM\Column(type: 'text')]
    private string $title;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $subtitle;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $authors;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $narrators;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $series;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $seriesPlace;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $publishedYear;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $publisher;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $asin;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $isbn;

    /** @var array<string, mixed> what the files beside the audio say */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $described;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $lockedFields;

    #[ORM\Column(type: 'bigint')]
    private int $lengthMs;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $coverImageId;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $coverHash;

    /** The folded words that a search compares. */
    #[ORM\Column(type: 'text')]
    private string $searchKey;

    /** @var list<string> beside `authors`, one key for one person however the name is spelled */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $authorKeys;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $seriesKey;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(AudiobookState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->libraryId = $state->libraryId;
        $this->title = (string) $state->facts->title;
        $this->subtitle = $state->facts->subtitle;
        $this->authors = $state->facts->authors;
        $this->narrators = $state->facts->narrators;
        $this->series = $state->facts->series;
        $this->seriesPlace = $state->facts->place;
        $this->publishedYear = $state->facts->year;
        $this->publisher = $state->facts->publisher;
        $this->description = $state->facts->description;
        $this->asin = $state->facts->asin;
        $this->isbn = $state->facts->isbn;
        $this->described = $state->described->toArray();
        $this->lockedFields = array_column($state->lockedFields, 'value');
        $this->lengthMs = $state->length;
        $this->coverImageId = $state->coverImageId;
        $this->coverHash = $state->coverHash;
        ['search' => $this->searchKey, 'authors' => $this->authorKeys, 'series' => $this->seriesKey] = self::keys($state->facts);
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }

    /** @return array{search: string, authors: list<string>, series: ?string} */
    public static function keys(BookFacts $facts): array
    {
        return [
            'search' => NameKey::ofBook([$facts->title, $facts->subtitle, $facts->series], [...$facts->authors, ...$facts->narrators]),
            'authors' => array_map(NameKey::of(...), $facts->authors),
            'series' => $facts->series === null ? null : NameKey::of($facts->series),
        ];
    }
}
