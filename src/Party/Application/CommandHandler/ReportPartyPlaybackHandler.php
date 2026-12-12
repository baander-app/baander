<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\ReportPartyPlaybackCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportPartyPlaybackHandler
{
    public function __construct(
        private PartyTimelines $timelines,
    ) {
    }

    /**
     * @return PartyTurnResult<mixed>
     *
     * @throws PartyNotFoundException when the party does not exist, or the user takes no live part in it
     * @throws PartyRefusedException  when the party has ended
     */
    #[AsMessageHandler]
    public function __invoke(ReportPartyPlaybackCommand $command): PartyTurnResult
    {
        return $this->timelines->take(
            $command->sessionId,
            static function (PartyTimeline $timeline, DateTimeImmutable $now) use ($command): void {
                $timeline->report(
                    $command->userId,
                    $command->deviceId,
                    $now,
                    $command->itemId,
                    $command->health,
                    $command->position,
                    $command->drift,
                    $command->loaded,
                    $command->ended,
                );
            },
        );
    }
}
