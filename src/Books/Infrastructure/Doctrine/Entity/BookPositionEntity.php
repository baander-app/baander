<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a member stands in a book. The columns of the place are null together, once the book was read, so that it
 * opens at its beginning. The foreign keys to users and books are declared by BooksForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_positions')]
#[ORM\Index(name: 'idx_book_positions_book_id', columns: ['book_id'])]
class BookPositionEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $userId,

        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $bookId,

        /** Names the text whose places are counted here. */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $numbering,

        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $section,

        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $charIndex,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $textBefore,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $textAfter,

        /** Of the characters of that text before the place, by which it is looked for in another one. */
        #[ORM\Column(type: 'float', nullable: true)]
        private ?float $share,

        /** How many characters of the book one reads before the place. */
        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $charactersBefore,

        /** How many one reads from the place to the end of what was in sight; null for a place from before this was kept. */
        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $charactersInSight,

        /** When the member's device reported this state; an older report changes nothing. */
        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $observedAt,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $readAt,
    ) {
    }
}
