<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\SeparateBookFileCommand;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Exception\LastBookFileException;
use App\Books\Application\Service\BookFiling;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SeparateBookFileHandler
{
    public function __construct(
        private BookCorrection $correction,
        private BookRepositoryInterface $books,
        private BookFiling $filing,
    ) {
    }

    /** @return PublicId of the book that the file became */
    #[AsMessageHandler]
    public function __invoke(SeparateBookFileCommand $command): PublicId
    {
        return $this->correction->of($command->book, function (Book $book) use ($command): PublicId {
            $files = $this->books->findFilesOfBook($book->getId());
            $file = array_find($files, static fn (BookFile $file): bool => $file->getPublicId()->equals($command->file))
                ?? throw BooksNotFoundException::file($command->file);
            if ($this->filing->otherFiles($file) === []) {
                throw new LastBookFileException();
            }

            return $this->filing->separate($file, $book)->getPublicId();
        });
    }
}
