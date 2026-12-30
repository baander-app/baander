<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\SetBookFinishedCommand;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookFinishedHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningProgress $progress,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetBookFinishedCommand $command): ListeningState
    {
        return $this->change->ofBook(
            $command->member,
            $command->book,
            $command->scope,
            fn (ListenedItem $book) => $this->progress->mark($command->member, $book, $command->finished),
        );
    }
}
