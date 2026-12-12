<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\CancelJoinRequestCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The user withdraws their request to join. A user without a pending request changes nothing.
 * The host hears of the withdrawal after the commit.
 */
final readonly class CancelJoinRequestHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
        private PartyJoinRequestRepositoryInterface $requests,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /** @throws PartyNotFoundException when the party does not exist */
    #[AsMessageHandler]
    public function __invoke(CancelJoinRequestCommand $command): void
    {
        $cancelled = $this->timelines->take(
            $command->sessionId,
            fn (PartyTimeline $timeline, DateTimeImmutable $now): ?PartyJoinRequestSettled => $this->cancel($now, $command),
        )->outcome;

        if ($cancelled !== null) {
            $this->eventDispatcher->dispatch($cancelled);
        }
    }

    private function cancel(DateTimeImmutable $now, CancelJoinRequestCommand $command): ?PartyJoinRequestSettled
    {
        $request = $this->guestList->pendingRequest($command->userId, $command->sessionId, $now);
        if ($request === null) {
            return null;
        }

        $this->requests->delete($request);

        return new PartyJoinRequestSettled($command->sessionId, $command->userId, JoinRequestOutcome::Cancelled);
    }
}
