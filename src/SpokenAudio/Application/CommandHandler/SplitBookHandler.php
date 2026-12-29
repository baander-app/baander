<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\Command\SplitBookCommand;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Application\Exception\NoFileLeftException;
use App\SpokenAudio\Application\Service\BookFiling;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SplitBookHandler
{
    public function __construct(
        private BookCorrection $correction,
        private AudiobookRepositoryInterface $books,
        private BookFiling $filing,
    ) {}

    /** @return PublicId of the book that the files became */
    #[AsMessageHandler]
    public function __invoke(SplitBookCommand $command): PublicId
    {
        /** @var array{Audiobook, FiledBooks} $split */
        $split = $this->correction->of($command->book, function (Audiobook $book) use ($command): array {
            $staying = [];
            foreach ($this->books->findFilesOfBooks([$book->getId()->toString()]) as $file) {
                $staying[$file->getPublicId()->toString()] = $file;
            }
            $leaving = [];
            foreach ($command->files as $id) {
                $leaving[$id->toString()] = $staying[$id->toString()] ?? $leaving[$id->toString()] ?? throw AudiobookNotFoundException::file($id);
                unset($staying[$id->toString()]);
            }

            return match (true) {
                $leaving === [] => throw InvalidBookCorrectionException::because('no_files'),
                // A file that is gone keeps no book alive.
                !array_any($staying, static fn (AudiobookFile $file): bool => $file->getState()->position !== null) => throw new NoFileLeftException(),
                default => $this->filing->split($book, array_values($leaving), array_values($staying)),
            };
        });
        [$book, $filed] = $split;
        $this->correction->finish($command->book, $filed);

        return $book->getPublicId();
    }
}
