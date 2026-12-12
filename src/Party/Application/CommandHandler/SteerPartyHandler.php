<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Two commands to one party serialize on its row lock, so each applies to what the one before it
 * committed and the last accepted command wins.
 */
final readonly class SteerPartyHandler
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
     * @throws AccessDeniedException  when the action needs control of playback or the host role the member lacks
     */
    #[AsMessageHandler]
    public function __invoke(SteerPartyCommand $command): PartyTurnResult
    {
        return $this->timelines->take(
            $command->sessionId,
            static function (PartyTimeline $timeline, DateTimeImmutable $now) use ($command): void {
                $timeline->steer(
                    $command->userId,
                    $command->action,
                    $now,
                    $command->position,
                    $command->enabled,
                );
            },
            $command->requestId,
        );
    }
}
