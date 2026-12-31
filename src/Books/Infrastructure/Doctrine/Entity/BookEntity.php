<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Books\Domain\Model\BookState;
use App\Books\Domain\ValueObject\BookFacts;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\NameKey;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign key to libraries is declared by BooksForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'books')]
#[ORM\UniqueConstraint(name: 'uniq_books_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_books_library_id', columns: ['library_id'])]
#[ORM\Index(name: 'idx_books_title_id', columns: ['title', 'id'])]
class BookEntity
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

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $authors;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $series;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $seriesNumber;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $publishedYear;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $publisher;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $language;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $lockedFields;

    #[ORM\Column(type: 'text')]
    private string $titleKey;

    /** @var list<string> beside `authors`, one key for one person however the name is spelled */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $authorKeys;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $seriesKey;

    /** The folded words that a search compares. */
    #[ORM\Column(type: 'text')]
    private string $searchKey;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(BookState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->libraryId = $state->libraryId;
        $this->title = (string) $state->facts->title;
        $this->authors = $state->facts->authors;
        $this->series = $state->facts->series;
        $this->seriesNumber = $state->facts->number;
        $this->publishedYear = $state->facts->year;
        $this->publisher = $state->facts->publisher;
        $this->language = $state->facts->language;
        $this->description = $state->facts->description;
        $this->lockedFields = array_column($state->lockedFields, 'value');
        ['title' => $this->titleKey, 'authors' => $this->authorKeys, 'series' => $this->seriesKey, 'search' => $this->searchKey] = self::keys($state->facts);
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }

    /** @return array{title: string, authors: list<string>, series: ?string, search: string} */
    public static function keys(BookFacts $facts): array
    {
        return [
            'title' => NameKey::of((string) $facts->title),
            'authors' => array_map(NameKey::of(...), $facts->authors),
            'series' => $facts->series === null ? null : NameKey::of($facts->series),
            'search' => NameKey::ofBook([$facts->title, $facts->series], $facts->authors),
        ];
    }
}
