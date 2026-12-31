<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's love of a book. Written only by DBAL statements (LoveStore), so no instance is ever
 * managed; the mapping keeps the table in schema comparison. Its book's or its
 * member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'book_loves')]
#[ORM\Index(name: 'idx_book_loves_user_id_loved_at_book_id', columns: ['user_id', 'loved_at', 'book_id'])]
class BookLoveEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'book_id', type: 'uuid')]
    private Uuid $bookId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'loved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $lovedAt;
}
