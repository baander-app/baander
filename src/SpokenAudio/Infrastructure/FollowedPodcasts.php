<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Library\Application\Port\KeptLibraryInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Looks for new episodes of all podcasts of a library, also of those whose feed is asked no more. */
final readonly class FollowedPodcasts implements KeptLibraryInterface
{
    public function __construct(
        private PodcastFeedStoreInterface $feeds,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function lookForNewTitles(Uuid $libraryId): void
    {
        foreach ($this->feeds->makeDue($libraryId, $this->clock->now()) as $show) {
            $this->bus->dispatch(new ReadPodcastFeedMessage($show->toString()));
        }
    }
}
