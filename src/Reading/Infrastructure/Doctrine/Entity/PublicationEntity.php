<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Reading\Domain\Model\PublicationState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** The foreign key to libraries is declared by ReadingForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'publications')]
#[ORM\UniqueConstraint(name: 'uniq_publications_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_publications_library_id_title_key', columns: ['library_id', 'title_key'])]
class PublicationEntity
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
    private string $titleKey;

    #[ORM\Column(type: 'text')]
    private string $title;

    #[ORM\Column(type: 'boolean')]
    private bool $titleLocked;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $rightToLeft;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $directionLocked;

    /** A code of two letters. PublicationLanguageStore alone writes this and the next two; the repository leaves them out. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $language = null;

    /** Whether an administrator set the language. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $languageLocked = false;

    /** The last change of an issue or a file whose words have been counted. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $languageReadAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    public function __construct(PublicationState $state)
    {
        $this->id = $state->id;
        $this->publicId = $state->publicId->toString();
        $this->libraryId = $state->libraryId;
        $this->titleKey = $state->titleKey;
        $this->title = $state->title;
        $this->titleLocked = $state->titleLocked;
        $this->rightToLeft = $state->rightToLeft;
        $this->directionLocked = $state->directionLocked;
        $this->createdAt = $state->createdAt;
        $this->updatedAt = $state->updatedAt;
    }
}
