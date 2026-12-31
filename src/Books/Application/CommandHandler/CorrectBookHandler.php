<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\CorrectBookCommand;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Repository\BookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CorrectBookHandler
{
    public function __construct(
        private BookCorrection $correction,
        private BookRepositoryInterface $books,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(CorrectBookCommand $command): void
    {
        $this->correction->of($command->book, function (Book $book) use ($command): void {
            $book->correct($command->change->applyTo($book->getFacts()), $command->change->changedFields());
            $this->books->save($book);
        });
    }
}
