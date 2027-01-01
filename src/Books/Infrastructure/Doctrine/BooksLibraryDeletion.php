<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\LibraryRows;
use Doctrine\DBAL\Connection;

/** Deletes the books of a library with their files and texts and the members' places, marks and loves. */
final readonly class BooksLibraryDeletion implements LibraryDeletionParticipantInterface
{
    public function __construct(
        private BookRepositoryInterface $books,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function lockSome(Uuid $libraryId, int $most): ?\Closure
    {
        $this->books->lockLibrary($libraryId);

        return new LibraryRows($this->connection, 'books', $most)->lockSome($libraryId);
    }
}
