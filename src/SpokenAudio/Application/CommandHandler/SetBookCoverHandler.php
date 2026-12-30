<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\SetBookCoverCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidCorrectionException;
use App\SpokenAudio\Application\Service\BookCovers;
use App\SpokenAudio\Application\Service\CoverPicture;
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
        $this->covers->choose($book, CoverPicture::fromFile($command->path) ?? throw InvalidCorrectionException::because('cover'));
    }
}
