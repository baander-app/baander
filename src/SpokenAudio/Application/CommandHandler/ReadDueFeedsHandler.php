<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\SpokenAudio\Application\Message\SubscribeFromListMessage;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Service\PodcastRemoval;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class ReadDueFeedsHandler
{
    /** Each is a message of its own; the others wait for the next run. */
    private const int AT_ONCE = 500;

    public function __construct(
        private PodcastFeedStoreInterface $feeds,
        private EpisodeQueueInterface $files,
        private AwaitedSubscriptionsInterface $awaited,
        private PodcastRemoval $removal,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    /** @return string the run's outcome, which the scheduler records */
    #[AsMessageHandler]
    public function __invoke(ReadDueFeedsCommand $command): string
    {
        $due = $this->feeds->due($this->clock->now(), self::AT_ONCE);
        foreach ($due as $show) {
            $this->bus->dispatch(new ReadPodcastFeedMessage($show->toString()));
        }
        // Takes up what a worker left when it died. It does nothing while a round runs.
        $this->files->askAgain($this->clock->now());
        $this->bus->dispatch(new FetchEpisodesMessage());
        foreach ($this->awaited->due($this->clock->now()) as $member) {
            $this->bus->dispatch(new SubscribeFromListMessage($member->toString()));
        }
        $this->removal->finish();

        return sprintf('Queued the reading of %d %s.', count($due), count($due) === 1 ? 'feed' : 'feeds');
    }
}
