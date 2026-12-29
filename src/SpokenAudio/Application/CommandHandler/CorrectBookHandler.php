<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\CorrectBookCommand;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CorrectBookHandler
{
    public function __construct(
        private BookCorrection $correction,
        private AudiobookRepositoryInterface $books,
    ) {}

    #[AsMessageHandler]
    public function __invoke(CorrectBookCommand $command): void
    {
        $this->correction->of($command->book, function (Audiobook $book) use ($command): void {
            $book->correct($command->change->applyTo($book->getFacts()), $command->change->changedFields());
            $this->books->save($book);
        });
    }
}
