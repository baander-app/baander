<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\SetEpisodeFinishedCommand;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetEpisodeFinishedHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningProgress $progress,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetEpisodeFinishedCommand $command): ListeningState
    {
        return $this->change->ofEpisode(
            $command->member,
            $command->episode,
            $command->scope,
            fn (ListenedItem $episode) => $this->progress->mark($command->member, $episode, $command->finished),
        );
    }
}
