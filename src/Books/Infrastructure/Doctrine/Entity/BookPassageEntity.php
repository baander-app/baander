<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** A part of a section that the search finds as one. The foreign key to files is declared by BooksForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_passages')]
#[ORM\Index(
    name: 'idx_book_passages_text_pgroonga_ngram',
    columns: ['text'],
    flags: ['pgroonga'],
    options: ['with' => "tokenizer='TokenNgram', normalizers='NormalizerNFKC150'"],
)]
class BookPassageEntity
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

        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private int $startIndex,

        #[ORM\Column(type: 'integer')]
        private int $endIndex,

        /** As a person reads it, without what is invisible, so it can be shorter or longer than the span. */
        #[ORM\Column(type: 'text')]
        private string $text,
    ) {
    }
}
