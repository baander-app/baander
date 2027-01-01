<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Port\TransactionPortInterface;
use App\SpokenAudio\Application\Command\CorrectShowCommand;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CorrectShowHandler
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private TransactionPortInterface $transaction,
    ) {}

    #[AsMessageHandler]
    public function __invoke(CorrectShowCommand $command): void
    {
        $found = $this->podcasts->findShowByPublicId($command->show) ?? throw PodcastNotFoundException::show($command->show);

        $this->transaction->run(function () use ($command, $found): void {
            $this->podcasts->lockShow($found->getLibraryId(), $found->getId());
            // Read again: whatever held the lock may have changed or removed the show.
            $show = $this->podcasts->findShow($found->getId()) ?? throw PodcastNotFoundException::show($command->show);
            $show->correct($command->change->applyTo($show->getFacts()), $command->change->changedFields());
            $this->podcasts->saveShow($show);
        });
    }
}
