<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\JoinBooksCommand;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Exception\InvalidBookCorrectionException;
use App\Books\Application\Service\BookFiling;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Repository\BookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class JoinBooksHandler
{
    public function __construct(
        private BookCorrection $correction,
        private BookRepositoryInterface $books,
        private BookFiling $filing,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(JoinBooksCommand $command): void
    {
        if ($command->book->equals($command->joined)) {
            throw InvalidBookCorrectionException::because('same_book');
        }

        $this->correction->of($command->book, function (Book $book) use ($command): void {
            $joined = $this->books->findByPublicId($command->joined) ?? throw BooksNotFoundException::book($command->joined);
            if (!$joined->getLibraryId()->equals($book->getLibraryId())) {
                throw InvalidBookCorrectionException::because('other_library');
            }
            $this->filing->joinForGood($joined, $book);
        });
    }
}
