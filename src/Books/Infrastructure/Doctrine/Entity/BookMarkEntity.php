<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** A member's bookmark of a place, or with a passage a highlight. The foreign keys to users and books are declared by BooksForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_marks')]
#[ORM\UniqueConstraint(name: 'uniq_book_marks_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(
    name: 'uniq_book_marks_user_id_book_id_numbering_section_char_index',
    columns: ['user_id', 'book_id', 'numbering', 'section', 'char_index'],
    options: ['where' => '(color IS NULL)'],
)]
#[ORM\Index(name: 'idx_book_marks_user_id_book_id', columns: ['user_id', 'book_id'])]
#[ORM\Index(name: 'idx_book_marks_book_id', columns: ['book_id'])]
class BookMarkEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\Column(type: 'text')]
        private string $publicId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $bookId,

        /** Names the text whose places are counted here. */
        #[ORM\Column(type: 'text')]
        private string $numbering,

        #[ORM\Column(type: 'integer')]
        private int $section,

        #[ORM\Column(type: 'integer')]
        private int $charIndex,

        #[ORM\Column(type: 'text')]
        private string $textBefore,

        #[ORM\Column(type: 'text')]
        private string $textAfter,

        /** Of the characters of that text before the place, by which it is looked for in another one. */
        #[ORM\Column(type: 'float', nullable: true)]
        private ?float $share,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $note,

        /** The characters of a highlight as places count them; null for a bookmark, as are the text and the color. */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $passage,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $text,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $color,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $updatedAt,
    ) {
    }
}
