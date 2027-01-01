<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\MessageHandler;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\SpokenAudio\Application\Service\FeedReading;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class ReadPodcastFeedHandler
{
    public function __construct(
        private FeedReading $reading,
        private MessageBusInterface $bus,
    ) {}

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(ReadPodcastFeedMessage $message): void
    {
        if ($this->reading->read(Uuid::fromString($message->show))) {
            $this->bus->dispatch(new FetchEpisodesMessage());
        }
    }
}
