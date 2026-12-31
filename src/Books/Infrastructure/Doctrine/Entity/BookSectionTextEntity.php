<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** The text of a section, one code point for each character that a place counts. The foreign key to files is declared by BooksForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_section_texts')]
class BookSectionTextEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $fileId,

        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private int $section,

        #[ORM\Column(type: 'text')]
        private string $text,

        /** @var list<int> where a paragraph or another block begins */
        #[ORM\Column(type: 'json', options: ['jsonb' => true])]
        private array $blocks,
    ) {
    }
}
