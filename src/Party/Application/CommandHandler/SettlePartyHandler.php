<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyTimelines;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SettlePartyHandler
{
    public function __construct(
        private PartyTimelines $timelines,
    ) {
    }

    /**
     * @return PartyTurnResult<mixed>
     *
     * @throws PartyNotFoundException when the party does not exist
     */
    #[AsMessageHandler]
    public function __invoke(SettlePartyCommand $command): PartyTurnResult
    {
        return $this->timelines->take($command->sessionId, static fn (): null => null);
    }
}
