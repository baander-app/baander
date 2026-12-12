<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Lets a user into a party: a member stays in, and a user the host has invited takes part,
 * resuming their earlier participation when they had left.
 *
 * The join runs under the party's row lock and decides on the participation and the invitation
 * as they are stored once its turn comes, so a revoke that has answered holds against it. A user
 * who is neither a member nor invited is answered as for a party that does not exist, and that
 * is decided before the party's state is looked at: whether the party has ended or is full shows
 * only to a user it admits. A member already holds a place, so neither a full party nor
 * switched-off parties turn them away from a party that is running. A new join needs parties
 * switched on and a place under the smaller of the party's own size and the server's limit, read
 * at each join, so a lowered limit refuses the next join and removes nobody. MemberJoined leaves
 * after the commit, and only for a user who was not a member.
 *
 * The join is a turn on the party timeline: the party is settled first, so a party whose end
 * fell due refuses the join as ended, and the joiner's lease and following device count from
 * the database instant of the turn.
 */
final readonly class JoinPartySessionHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyMemberPortInterface $memberPort,
        private PartyInvitationPortInterface $invitationPort,
        private EventDispatcherInterface $eventDispatcher,
        private PartyLimits $limits,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist, or the user is neither a member of it nor invited to it
     * @throws PartyRefusedException  when the party has ended, or, for a user who is not a member, parties are switched off or the party is full
     */
    #[AsMessageHandler]
    public function __invoke(JoinPartySessionCommand $command): PartyMembership
    {
        /** @var array{PartyMembership, MemberJoined|null} $outcome */
        $outcome = $this->timelines->take(
            $command->getSessionId(),
            fn (PartyTimeline $timeline, DateTimeImmutable $now): array => $this->join($timeline, $now, $command),
        )->outcome;
        [$membership, $joined] = $outcome;

        if ($joined !== null) {
            $this->eventDispatcher->dispatch($joined);
        }

        return $membership;
    }

    /** @return array{PartyMembership, MemberJoined|null} the user's membership, and the join to announce when they were not a member */
    private function join(PartyTimeline $timeline, DateTimeImmutable $now, JoinPartySessionCommand $command): array
    {
        $session = $timeline->session();
        $sessionId = $session->getId();
        $userId = $command->getUserId();
        $device = $command->getDeviceId();

        $participant = $timeline->member($userId);
        if ($participant !== null && $participant->isMember()) {
            $this->refuseAnEndedParty($session);
            if ($device !== null) {
                $timeline->follow($userId, $device, $now);
            }

            return [new PartyMembership($participant, $session->roleOf($userId)), null];
        }

        if (!$this->invitationPort->isInvited($userId, $sessionId)) {
            throw new PartyNotFoundException();
        }
        $this->refuseAnEndedParty($session);
        $this->limits->requirePartiesOn();
        if ($this->memberPort->countLiveBySession($sessionId) >= min($session->getMaxMembers(), $this->limits->memberLimit())) {
            throw new PartyRefusedException(PartyRefusal::Full);
        }

        $role = $session->roleOf($userId);
        $participant = $this->memberPort->join($userId, $sessionId, $now);
        $timeline->admit($participant);
        if ($device !== null) {
            $timeline->follow($userId, $device, $now);
        }

        return [
            new PartyMembership($participant, $role),
            new MemberJoined(sessionId: $sessionId, userId: $userId, role: $role->value),
        ];
    }

    private function refuseAnEndedParty(SyncedPartySession $session): void
    {
        if (!$session->isActive()) {
            throw new PartyRefusedException(PartyRefusal::Ended);
        }
    }
}
