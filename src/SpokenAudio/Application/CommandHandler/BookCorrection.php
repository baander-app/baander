<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Service\BookCovers;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;

/** Runs an administrator's change of a book while no import and no other correction writes in its library. */
final readonly class BookCorrection
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private BookCovers $covers,
        private TransactionPortInterface $transaction,
    ) {}

    /**
     * @template T
     *
     * @param callable(Audiobook): T $correct
     *
     * @return T
     *
     * @throws AudiobookNotFoundException
     */
    public function of(PublicId $book, callable $correct): mixed
    {
        $found = $this->books->findByPublicId($book) ?? throw AudiobookNotFoundException::book($book);

        return $this->transaction->run(function () use ($book, $found, $correct): mixed {
            $this->books->lockLibrary($found->getLibraryId());
            // Read again: whatever held the lock may have changed the book or joined it to another.
            $locked = $this->books->find($found->getId()) ?? throw AudiobookNotFoundException::book($book);

            return $correct($locked);
        });
    }

    /** Shows the covers of books whose files moved, after the transaction that moved them. */
    public function finish(PublicId $book, FiledBooks $filed): void
    {
        $libraryId = $this->books->findByPublicId($book)?->getLibraryId();
        foreach ($libraryId === null ? [] : $filed->covers as $source) {
            $this->covers->refresh($libraryId, $source);
        }
        $this->covers->remove(...$filed->formerCovers);
    }
}
