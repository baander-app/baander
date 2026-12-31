<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;

/** Runs an administrator's change of a book while no import and no other correction writes in its library. */
final readonly class BookCorrection
{
    public function __construct(
        private BookRepositoryInterface $books,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Book): T $correct
     *
     * @return T
     *
     * @throws BooksNotFoundException
     */
    public function of(PublicId $book, callable $correct): mixed
    {
        $found = $this->books->findByPublicId($book) ?? throw BooksNotFoundException::book($book);

        return $this->transaction->run(function () use ($book, $found, $correct): mixed {
            $this->books->lockLibrary($found->getLibraryId());
            // Read again: whatever held the lock may have changed the book or joined it to another.
            $locked = $this->books->find($found->getId()) ?? throw BooksNotFoundException::book($book);

            return $correct($locked);
        });
    }
}
