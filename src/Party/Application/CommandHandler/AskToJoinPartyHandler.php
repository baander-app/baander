<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\AskToJoinPartyCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A user without an invitation asks the host of a running party to let them in. A live member or
 * an invited user has no need to ask, and asking changes nothing for them; a pending request
 * stays as it is, and a lapsed one is made anew. A decline or a removal keeps the user from
 * asking, and switched-off parties take no requests. The host hears of a new request after the
 * commit.
 *
 * The request is a turn on the party, so it is decided under the party's row lock against the
 * host's answers and the party's end.
 */
final readonly class AskToJoinPartyHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyInvitationPortInterface $invitations,
        private PartyJoinRequestRepositoryInterface $requests,
        private PartyGuestList $guestList,
        private PartyUserLockPortInterface $userLocks,
        private PartyLimits $limits,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws PartyRefusedException  when the party has ended, a bar keeps the user out or parties are switched off
     * @throws AccessDeniedException  when the user's account was deleted meanwhile
     */
    #[AsMessageHandler]
    public function __invoke(AskToJoinPartyCommand $command): void
    {
        $asked = $this->timelines->take(
            $command->sessionId,
            fn (PartyTimeline $timeline, DateTimeImmutable $now): ?PartyJoinRequested => $this->ask($timeline, $now, $command),
        )->outcome;

        if ($asked !== null) {
            $this->eventDispatcher->dispatch($asked);
        }
    }

    private function ask(PartyTimeline $timeline, DateTimeImmutable $now, AskToJoinPartyCommand $command): ?PartyJoinRequested
    {
        $session = $timeline->session();
        $sessionId = $session->getId();
        $userId = $command->userId;
        if (!$session->isActive()) {
            throw new PartyRefusedException(PartyRefusal::Ended);
        }
        if ($timeline->member($userId)?->isLive() === true || $this->invitations->isInvited($userId, $sessionId)) {
            return null;
        }
        $bar = $this->guestList->barOf($userId, $sessionId);
        if ($bar !== null) {
            throw new PartyRefusedException(PartyRefusal::forBar($bar->getSource()));
        }
        $this->limits->requirePartiesOn();
        if ($this->guestList->pendingRequest($userId, $sessionId, $now) !== null) {
            return null;
        }
        if (!$this->userLocks->holdForReference($userId)) {
            throw new AccessDeniedException('This account cannot join parties.');
        }

        $this->requests->save(PartyJoinRequest::ask($userId, $sessionId, $now));

        return new PartyJoinRequested($sessionId, $userId);
    }
}
