<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Port\TransactionPortInterface;
use App\SpokenAudio\Application\Command\CorrectEpisodeCommand;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CorrectEpisodeHandler
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private TransactionPortInterface $transaction,
    ) {}

    #[AsMessageHandler]
    public function __invoke(CorrectEpisodeCommand $command): void
    {
        $found = $this->podcasts->findEpisodeByPublicId($command->episode) ?? throw PodcastNotFoundException::episode($command->episode);

        $this->transaction->run(function () use ($command, $found): void {
            $this->podcasts->lockShow($found->getState()->libraryId, $found->getState()->showId);
            // Read again: whatever held the lock may have changed the episode.
            $episode = $this->podcasts->findEpisode($found->getId()) ?? throw PodcastNotFoundException::episode($command->episode);
            $episode->correct($command->change->applyTo($episode->getFacts()), $command->change->changedFields());
            $this->podcasts->saveEpisode($episode);
        });
    }
}
