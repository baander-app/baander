<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Books\Domain\Model\BookFileState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to books, libraries and images are declared by BooksForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_files')]
#[ORM\UniqueConstraint(name: 'uniq_book_files_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_book_files_library_id_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'idx_book_files_book_id', columns: ['book_id'])]
#[ORM\Index(name: 'idx_book_files_library_id_hash', columns: ['library_id', 'hash'])]
#[ORM\Index(name: 'idx_book_files_library_id_text_digest', columns: ['library_id', 'text_digest'])]
#[ORM\Index(name: 'idx_book_files_library_id_identifier', columns: ['library_id', 'identifier'])]
#[ORM\Index(name: 'idx_book_files_cover_image_id', columns: ['cover_image_id'])]
class BookFileEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $bookId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    #[ORM\Column(type: 'text')]
    private string $path;

    #[ORM\Column(type: 'text')]
    private string $relativePath;

    #[ORM\Column(type: 'text')]
    private string $hash;

    #[ORM\Column(type: 'bigint')]
    private int $size;

    #[ORM\Column(type: 'boolean')]
    private bool $placed;

    #[ORM\Column(type: 'text')]
    private string $condition;

    /** @var array<string, mixed> what the file says of itself, as BookFacts keeps it */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $stated;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $identifier;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $textDigest;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $numbering;

    /** @var array<string, mixed> as BookLayout keeps it */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $layout;

    /** That of the layout, for the share of a book in lists. */
    #[ORM\Column(type: 'integer')]
    private int $characterCount;

    #[ORM\Column(type: 'integer')]
    private int $rulesVersion;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $coverImageId;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(BookFileState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->bookId = $state->bookId;
        $this->libraryId = $state->libraryId;
        $this->path = $state->path;
        $this->relativePath = $state->relativePath;
        $this->hash = $state->hash;
        $this->size = $state->size;
        $this->placed = $state->isPlaced;
        $this->condition = $state->contents->condition->value;
        $this->stated = $state->contents->stated->toArray();
        $this->identifier = $state->contents->identifier;
        $this->textDigest = $state->contents->textDigest;
        $this->numbering = $state->contents->numbering;
        $this->layout = $state->contents->layout->toArray();
        $this->characterCount = $state->contents->layout->characterCount();
        $this->rulesVersion = $state->contents->rules;
        $this->coverImageId = $state->contents->coverImageId;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
