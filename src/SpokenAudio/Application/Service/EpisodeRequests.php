<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\MessageHandler\FetchEpisodesHandler;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Query\EpisodeFile;
use App\SpokenAudio\Domain\ValueObject\FileState;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Gets the file of an episode for a member who wants to hear it. */
final readonly class EpisodeRequests
{
    public function __construct(
        private EpisodeQueueInterface $queue,
        private EpisodeStorage $storage,
        private WorkRounds $rounds,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    /** @return ?EpisodeFile null for an episode that the member cannot open */
    public function state(PublicId $episode, LibraryReadScope $scope): ?EpisodeFile
    {
        return $this->queue->fileOf($episode, $scope);
    }

    /**
     * Asks for the file, unless it is here or on its way.
     *
     * @param callable(): void $spend asked before a fetch begins; what it throws prevents it
     */
    public function ask(PublicId $episode, LibraryReadScope $scope, callable $spend): ?EpisodeFile
    {
        $file = $this->queue->fileOf($episode, $scope);
        if ($file?->isHere() === true && $this->storage->releaseIfGone($episode)) {
            $file = new EpisodeFile(FileState::None);
        }
        if ($file === null || $file->isHere()) {
            return $file;
        }
        $isNew = $file->state === FileState::None || $file->state === FileState::Failed;
        if ($isNew) {
            $spend();
        }
        // Also for one that is on its way: it comes before those that nobody waits for now.
        $this->queue->ask($episode, $this->clock->now());
        if ($isNew || !$this->rounds->isRunning(FetchEpisodesHandler::WORK)) {
            $this->bus->dispatch(new FetchEpisodesMessage());
        }

        return $this->queue->fileOf($episode, $scope);
    }
}
