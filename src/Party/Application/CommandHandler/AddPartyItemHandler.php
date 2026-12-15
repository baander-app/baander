<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\AddPartyItemCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyCommandReceiptPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyQueueing;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Exception\PartyQueueFullException;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Adds what a member names to the end of the party's queue, in a turn, so every member sees it.
 * The member must see the media in their own libraries; the catalogue is read before the turn
 * locks the party. Switched-off parties take no more items.
 *
 * A request ID the party accepted before answers with the revision its add produced before any
 * of those checks, so the answer holds after the media became invisible to the member or parties
 * were switched off. A replay that arrives while its first add is still in its turn finds no
 * receipt yet and is checked as a new add: when the media became invisible inside that window it
 * answers as for media that does not exist, and otherwise it waits for the turn and answers with
 * the revision.
 */
final readonly class AddPartyItemHandler
{
    public function __construct(
        private PartySessionPortInterface $sessions,
        private PartyLimits $limits,
        private PartyQueueing $queueing,
        private PartyTimelines $timelines,
        private PartyCommandReceiptPortInterface $receipts,
    ) {
    }

    /**
     * @return PartyTurnResult<list<PartyItem>|null> the items the command added; null when it was sent before
     *
     * @throws PartyNotFoundException      when the party does not exist, or the user takes no live part in it
     * @throws PartyMediaNotFoundException when the media does not exist or the member cannot see it
     * @throws InvalidInputException       when the party's kind does not play the media
     * @throws PartyRefusedException       when parties are switched off, the party has ended or its queue is full
     */
    #[AsMessageHandler]
    public function __invoke(AddPartyItemCommand $command): PartyTurnResult
    {
        if ($this->receipts->revisionOf($command->sessionId, $command->requestId) !== null) {
            // The turn answers the stored revision under the party's lock and applies nothing.
            return $this->timelines->take($command->sessionId, static fn (): null => null, $command->requestId);
        }

        $this->limits->requirePartiesOn();
        $session = $this->sessions->findByUuid($command->sessionId) ?? throw new PartyNotFoundException();
        $media = $this->queueing->resolve($command->userId, $session->getKind(), $command->item);

        return $this->timelines->take(
            $command->sessionId,
            function (PartyTimeline $timeline) use ($command, $media): array {
                $items = $this->queueing->items($timeline->session(), $command->userId, $media, $timeline->nextQueuePosition());
                try {
                    $timeline->enqueue($command->userId, $items);
                } catch (PartyQueueFullException) {
                    throw new PartyRefusedException(PartyRefusal::QueueFull);
                }

                return $items;
            },
            $command->requestId,
        );
    }
}
