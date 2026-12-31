<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Reading\Domain\Model\IssueCopyState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to issues, libraries and images are declared by ReadingForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'issue_copies')]
#[ORM\UniqueConstraint(name: 'uniq_issue_copies_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_issue_copies_library_id_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'idx_issue_copies_library_id_hash', columns: ['library_id', 'hash'])]
#[ORM\Index(name: 'idx_issue_copies_issue_id', columns: ['issue_id'])]
#[ORM\Index(name: 'idx_issue_copies_cover_image_id', columns: ['cover_image_id'])]
class IssueCopyEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $issueId;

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
    private bool $nameRead;

    #[ORM\Column(type: 'text')]
    private string $condition;

    #[ORM\Column(type: 'integer')]
    private int $pageCount;

    /** @var list<array{float, float}> width and height of each page, in points or in the pixels of a comic */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $pageSizes;

    #[ORM\Column(type: 'boolean')]
    private bool $hasText;

    /** Whether words were recognized on a page without text. PageRecognitionStore sets it; `hasText` speaks of the file alone. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $hasRecognizedText = false;

    #[ORM\Column(type: 'boolean')]
    private bool $fullyRead;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $coverFingerprint;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $coverImageId;

    /** @var array<string, bool|int|string>|null what the file says of itself, as StatedIssue keeps it */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    private ?array $stated;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(IssueCopyState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->issueId = $state->issueId;
        $this->libraryId = $state->libraryId;
        $this->path = $state->path;
        $this->relativePath = $state->relativePath;
        $this->hash = $state->hash;
        $this->size = $state->size;
        $this->nameRead = $state->nameRead;
        $this->condition = $state->contents->condition->value;
        $this->pageCount = count($state->contents->pageSizes);
        $this->pageSizes = $state->contents->pageSizes;
        $this->hasText = $state->contents->hasText;
        $this->fullyRead = $state->contents->fullyRead;
        $this->coverFingerprint = $state->contents->cover?->toString();
        $this->coverImageId = $state->contents->coverImageId;
        $this->stated = $state->contents->stated?->toArray();
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
