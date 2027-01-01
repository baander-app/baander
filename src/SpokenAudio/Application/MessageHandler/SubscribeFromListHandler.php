<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\MessageHandler;

use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Message\SubscribeFromListMessage;
use App\SpokenAudio\Application\Service\ListSubscribing;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/** Runs a round for the lists of a member, a podcast in each message, so that other work comes in between. */
final readonly class SubscribeFromListHandler
{
    /** Names the rounds, with the member behind it. */
    public const string WORK = 'spoken_audio.list.';

    /** A list asks foreign hosts no faster than a member who enters addresses may. */
    private const int PAUSE_MS = 6000;

    public function __construct(
        private ListSubscribing $subscribing,
        private WorkRounds $rounds,
        private MessageBusInterface $bus,
    ) {}

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(SubscribeFromListMessage $message): void
    {
        $work = self::WORK . $message->member;
        $round = $message->round ?? $this->rounds->start($work);
        if ($round === null || !$this->rounds->hold($work, $round)) {
            return;
        }
        $member = Uuid::fromString($message->member);
        try {
            if ($this->subscribing->turn($member) && $this->subscribing->isDue($member)) {
                $this->goOn(new SubscribeFromListMessage($message->member, $round));

                return;
            }
        } catch (Throwable $failure) {
            // Otherwise the message's own retry would find this round running and leave the work to it.
            $this->rounds->end($work, $round);

            throw $failure;
        }
        $this->rounds->end($work, $round);
        // The member can bring a list while the round ends.
        if ($this->subscribing->isDue($member)) {
            $this->goOn(new SubscribeFromListMessage($message->member));
        }
    }

    private function goOn(SubscribeFromListMessage $next): void
    {
        $this->bus->dispatch($next, [new DelayStamp(self::PAUSE_MS)]);
    }
}
