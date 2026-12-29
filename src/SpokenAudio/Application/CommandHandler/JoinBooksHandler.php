<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\JoinBooksCommand;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Application\Service\BookFiling;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class JoinBooksHandler
{
    public function __construct(
        private BookCorrection $correction,
        private AudiobookRepositoryInterface $books,
        private BookFiling $filing,
    ) {}

    #[AsMessageHandler]
    public function __invoke(JoinBooksCommand $command): void
    {
        if ($command->book->equals($command->joined)) {
            throw InvalidBookCorrectionException::because('same_book');
        }

        $filed = $this->correction->of($command->book, function (Audiobook $book) use ($command): FiledBooks {
            $joined = $this->books->findByPublicId($command->joined) ?? throw AudiobookNotFoundException::book($command->joined);
            if (!$joined->getLibraryId()->equals($book->getLibraryId())) {
                throw InvalidBookCorrectionException::because('other_library');
            }

            return $this->filing->join($book, $joined);
        });
        $this->correction->finish($command->book, $filed);
    }
}
