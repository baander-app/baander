<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes a member out of a party; their participation stays as the record that they took part.
 * When the host leaves, the earliest-joined remaining member becomes the host; when nobody
 * remains, the party ends.
 *
 * The leave runs under the party's row lock, so it decides on the host and the members as they
 * are stored once its turn comes. A user who is not a member changes nothing. The events leave
 * after the commit: the live room drops the member's sockets on MemberLeft, and dropped before
 * the leave is visible, a socket joining meanwhile would stay in the room.
 */
final readonly class LeavePartySessionHandler
{
    public function __construct(
        private PartySessionPortInterface $sessionPort,
        private PartyMemberPortInterface $memberPort,
        private TransactionPortInterface $transaction,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(LeavePartySessionCommand $command): void
    {
        $events = $this->transaction->run(
            fn (): array => $this->leave($command->getSessionId(), $command->getUserId()),
        );

        foreach ($events as $event) {
            $this->eventDispatcher->dispatch($event);
        }
    }

    /**
     * @return list<MemberLeft|PartySessionEnded> what the leave changed: MemberLeft first, so the
     *                                            live room drops the member before it closes
     */
    private function leave(Uuid $sessionId, Uuid $userId): array
    {
        $session = $this->sessionPort->lockByUuid($sessionId);
        if ($session === null || !$this->memberPort->leave($userId, $sessionId, LeaveReason::Left)) {
            return [];
        }

        $left = new MemberLeft(sessionId: $sessionId, userId: $userId);
        if (!$session->isHostedBy($userId)) {
            return [$left];
        }

        $newHost = $this->memberPort->findMembersBySession($sessionId) |> $this->earliestJoined(...);
        if ($newHost === null) {
            $session->endSession();
            $this->sessionPort->save($session);

            return [$left, new PartySessionEnded(sessionId: $sessionId, hostUserId: $userId)];
        }

        $session->transferHost($newHost->getUserId());
        $this->sessionPort->save($session);

        return [$left];
    }

    /** @param list<PartyParticipant> $members */
    private function earliestJoined(array $members): ?PartyParticipant
    {
        usort($members, static fn (PartyParticipant $a, PartyParticipant $b): int => $a->getJoinedAt() <=> $b->getJoinedAt());

        return array_first($members);
    }
}
