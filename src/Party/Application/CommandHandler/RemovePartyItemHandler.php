<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\RemovePartyItemCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyQueueCuration;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** The removed item is deleted in the turn's transaction: a removed item is not part of the recap. */
final readonly class RemovePartyItemHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyItemRepositoryInterface $items,
    ) {
    }

    /**
     * @return PartyTurnResult<mixed>
     *
     * @throws PartyNotFoundException when the party does not exist, or the user takes no live part in it
     * @throws NotFoundException      when the queue holds no such item
     * @throws ConflictException      when the item is current or finished
     * @throws PartyRefusedException  when the party has ended
     * @throws AccessDeniedException  when the user is not the party's host
     */
    #[AsMessageHandler]
    public function __invoke(RemovePartyItemCommand $command): PartyTurnResult
    {
        return $this->timelines->take(
            $command->sessionId,
            function (PartyTimeline $timeline) use ($command): void {
                $item = PartyQueueCuration::run(static fn (): PartyItem => $timeline->remove($command->userId, $command->itemId));
                $this->items->remove($item);
            },
            $command->requestId,
        );
    }
}
