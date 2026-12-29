<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\SetBookCoverCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Application\Service\BookCovers;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookCoverHandler
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private BookCovers $covers,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetBookCoverCommand $command): void
    {
        $book = $this->books->findByPublicId($command->book) ?? throw AudiobookNotFoundException::book($command->book);
        $size = is_file($command->path) && is_readable($command->path) ? filesize($command->path) : false;
        $picture = $size === false || $size > BookCovers::MAX_BYTES ? false : file_get_contents($command->path);
        if ($picture === false || !$this->covers->choose($book, $picture)) {
            throw InvalidBookCorrectionException::because('cover');
        }
    }
}
