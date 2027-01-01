<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/**
 * The text of a page that has any, from the file or recognized on its picture. The foreign key to copies is
 * declared by ReadingForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'issue_page_texts')]
#[ORM\Index(
    name: 'idx_issue_page_texts_searched_pgroonga_ngram',
    columns: ['searched'],
    flags: ['pgroonga'],
    options: ['with' => "tokenizer='TokenNgram', normalizers='NormalizerNFKC150'"],
)]
class IssuePageTextEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $copyId,

        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private int $page,

        #[ORM\Column(type: 'text')]
        private string $text,

        /** The same in the form in which the index finds words, which IndexedText makes. */
        #[ORM\Column(type: 'text')]
        private string $searched,

        /** @var list<array{string, int, int, int, int, int, int}>|null the words that were recognized: text, edges, line and block; null when the file has the text */
        #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
        private ?array $words = null,
    ) {
    }
}
