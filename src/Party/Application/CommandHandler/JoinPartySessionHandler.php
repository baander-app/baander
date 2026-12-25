<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Lets a user into a party: a member stays in, and a user the host has invited, or the party's
 * room remembers, takes part, resuming their earlier participation when they had left.
 *
 * The join locks the joining user's row FOR SHARE and then the party's row, the lock order Auth's
 * disable and delete follow, and decides on the participation, the bar and the invitation as they
 * are stored once its turn comes, so a revoke or a removal that has answered holds against it.
 * A disable or delete of the user either commits first, and the join refuses the account, or
 * waits for the join and then finds the new participation.
 *
 * A member already holds a place, so neither a full party nor switched-off parties turn them away
 * from a party that is running, and a join from another device makes that device the one they
 * follow on. Anyone else is refused with the reason in this order: an ended party, a bar,
 * neither a place on the room's list nor an invitation, switched-off parties, a full party (a
 * place under the smaller of the party's own size and the server's limit, read at each join, so
 * a lowered limit refuses the next join and removes nobody), and last a live part in another
 * party, which they leave first. Two joins of one
 * user to two parties can both pass that last check before either commits; the unique index on
 * live participations refuses the second insert with the same answer. MemberJoined leaves after
 * the commit, and only for a user who was not a member.
 *
 * The join is a turn on the party timeline: the party is settled first, so a party whose end fell
 * due refuses the join as ended, and the joiner's lease and following device count from the
 * database instant of the turn.
 */
final readonly class JoinPartySessionHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyMemberPortInterface $memberPort,
        private EventDispatcherInterface $eventDispatcher,
        private PartyLimits $limits,
        private PartySessionPortInterface $sessionPort,
        private PartyUserLockPortInterface $userLocks,
        private PartyGuestList $guestList,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws PartyRefusedException  when the party has ended, or, for a user who is not a member, a bar keeps them out, they
     *                                hold no invitation and its room does not remember them, parties are switched off, the
     *                                party is full or they take part in another party
     * @throws AccessDeniedException  when the user's account was disabled or deleted meanwhile
     */
    #[AsMessageHandler]
    public function __invoke(JoinPartySessionCommand $command): PartyMembership
    {
        $userId = $command->getUserId();
        /** @var array{PartyMembership, MemberJoined|null} $outcome */
        $outcome = $this->timelines->take(
            $command->getSessionId(),
            fn (PartyTimeline $timeline, DateTimeImmutable $now): array => $this->join($timeline, $now, $command),
            first: fn () => $this->holdJoiningUser($userId),
        )->outcome;
        [$membership, $joined] = $outcome;

        if ($joined !== null) {
            $this->eventDispatcher->dispatch($joined);
        }

        return $membership;
    }

    private function holdJoiningUser(Uuid $userId): void
    {
        if (!$this->userLocks->holdForJoin($userId)) {
            throw new AccessDeniedException('This account cannot join parties.');
        }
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

        $this->refuseAnEndedParty($session);
        $bar = $this->guestList->barOf($userId, $sessionId);
        if ($bar !== null) {
            throw new PartyRefusedException(PartyRefusal::forBar($bar->getSource()));
        }
        if (!$this->guestList->isExpected($session, $userId)) {
            throw new PartyRefusedException(PartyRefusal::NotInvited);
        }
        $this->limits->requirePartiesOn();
        if ($this->memberPort->countLiveBySession($sessionId) >= min($session->getMaxMembers(), $this->limits->memberLimit())) {
            throw new PartyRefusedException(PartyRefusal::Full);
        }
        if ($this->sessionPort->findActiveSessionsForMember($userId) !== []) {
            throw new PartyRefusedException(PartyRefusal::InAnotherParty);
        }

        $role = $session->roleOf($userId);
        $participant = $this->memberPort->join($userId, $sessionId, $now);
        $this->guestList->reopenInvitation($userId, $sessionId);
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
