<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Lets the host end the party. Every live participation ends with it, in the same transaction:
 * a participation left open would keep its user out of every other party.
 */
final readonly class EndPartySessionHandler
{
    public function __construct(
        private PartySessionPortInterface $sessionPort,
        private PartyMemberPortInterface $memberPort,
        private TransactionPortInterface $transaction,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws AccessDeniedException when the caller is not the party's host
     */
    #[AsMessageHandler]
    public function __invoke(EndPartySessionCommand $command): void
    {
        $ended = $this->transaction->run(function () use ($command): ?PartySessionEnded {
            $session = $this->sessionPort->lockByUuid($command->getSessionId());
            if ($session === null) {
                return null;
            }

            if (!$session->isHostedBy($command->getUserId())) {
                throw new AccessDeniedException('Only the host may end the party.');
            }

            $session->endSession();
            $this->sessionPort->save($session);
            $this->memberPort->leaveAll($session->getId(), LeaveReason::PartyEnded);

            return new PartySessionEnded(sessionId: $session->getId(), hostUserId: $command->getUserId());
        });

        if ($ended !== null) {
            $this->eventDispatcher->dispatch($ended);
        }
    }
}
