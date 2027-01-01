<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\MessageHandler;

use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Service\WorkRounds;
use App\SpokenAudio\Application\DTO\TurnEnd;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Service\EpisodeFetching;
use App\SpokenAudio\Application\Service\EpisodeStorage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Runs a round of fetching, a turn in each message. The smallest deployments have a single consumer, so whatever else
 * waits on the async transport comes between two turns.
 */
final readonly class FetchEpisodesHandler
{
    /** Names the rounds; one runs at a time on the whole installation. */
    public const string WORK = 'spoken_audio.fetching';

    private const int SECOND_LOOK_MS = 2000;

    public function __construct(
        private EpisodeFetching $fetching,
        private EpisodeStorage $storage,
        private EpisodeQueueInterface $queue,
        private WorkRounds $rounds,
        private JobCancellationCheckpointInterface $cancellation,
        private MessageBusInterface $bus,
    ) {}

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(FetchEpisodesMessage $message): void
    {
        $round = $message->round ?? $this->rounds->start(self::WORK);
        if ($round === null || !$this->rounds->hold(self::WORK, $round)) {
            return;
        }
        try {
            $this->cancellation->check();
            $end = $this->fetching->turn($this->cancellation->check(...));
            if ($end === TurnEnd::Next) {
                $this->bus->dispatch(new FetchEpisodesMessage($round));

                return;
            }
            if ($end !== TurnEnd::Busy) {
                $this->storage->tidy();
            }
        } catch (Throwable $failure) {
            // Otherwise the message's own retry would find this round running and leave the work to it.
            $this->rounds->end(self::WORK, $round);

            throw $failure;
        }
        $this->rounds->end(self::WORK, $round);
        // Somebody can ask while the round ends, and a reading can hold the rows of its show for a moment.
        if ($end === TurnEnd::Nothing && $this->queue->isWaiting()) {
            $this->bus->dispatch(new FetchEpisodesMessage(), [new DelayStamp(self::SECOND_LOOK_MS)]);
        }
    }
}
