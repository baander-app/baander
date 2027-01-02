<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use Doctrine\DBAL\Connection;

/** The places and marks of a member in books. */
final readonly class BooksAccountRows implements AccountDeletionPartInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        return new MemberRows($this->connection, 'book_positions', 'book_id')->lockSome($userId, $most)
            ?? new MemberRows($this->connection, 'book_marks', order: 'book_id, id')->lockSome($userId, $most);
    }
}
