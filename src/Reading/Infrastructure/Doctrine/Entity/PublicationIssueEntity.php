<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Reading\Domain\Model\IssueState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign keys to libraries and publications are declared by ReadingForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'publication_issues')]
#[ORM\UniqueConstraint(name: 'uniq_publication_issues_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_publication_issues_publication_id', columns: ['publication_id'])]
#[ORM\Index(name: 'idx_publication_issues_library_id', columns: ['library_id'])]
class PublicationIssueEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $libraryId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $publicationId;

    #[ORM\Column(type: 'text', options: ['default' => 'magazine'])]
    private string $kind;

    /** The day of the issue, or the first of its month. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?DateTimeImmutable $issueDate;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $datePrecision;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $week;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $number;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $year;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $name;

    /** Newest first is ORDER BY sort_date DESC NULLS LAST, sort_number DESC NULLS FIRST. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?DateTimeImmutable $sortDate;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $sortNumber;

    #[ORM\Column(type: 'boolean')]
    private bool $designationLocked;

    #[ORM\Column(type: 'boolean')]
    private bool $publicationLocked;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(IssueState $state)
    {
        $sort = $state->designation->sortKey($state->kind);
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->libraryId = $state->libraryId;
        $this->publicationId = $state->publicationId;
        $this->kind = $state->kind->value;
        $this->issueDate = $state->designation->date?->firstDay;
        $this->datePrecision = $state->designation->date?->precision->value;
        $this->week = $state->designation->week;
        $this->number = $state->designation->number;
        $this->year = $state->designation->year;
        $this->name = $state->designation->name;
        $this->sortDate = $sort->date;
        $this->sortNumber = $sort->number;
        $this->designationLocked = $state->designationLocked;
        $this->publicationLocked = $state->publicationLocked;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
