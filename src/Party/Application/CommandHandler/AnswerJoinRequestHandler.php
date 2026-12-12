<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\AnswerJoinRequestCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Exception\NotFoundException;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The host answers a pending request to join. Admitting it invites the user, refused while the
 * party is full; declining it bars the user from asking again until the host invites them by
 * name. The requester hears the answer after the commit; the invitation goes to the outbox with
 * the admission, for the user's notification.
 *
 * The answer is a turn on the party, decided under its row lock, so it meets a cancel or a lapse
 * of the request, a join filling the party, or the party's end in one order.
 */
final readonly class AnswerJoinRequestHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
        private PartyMemberPortInterface $members,
        private PartyLimits $limits,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws AccessDeniedException  when the caller is not the party's host
     * @throws NotFoundException      when no user has the named public ID, or their request is not pending
     * @throws PartyRefusedException  when the party has ended, or, for an admission, is full
     */
    #[AsMessageHandler]
    public function __invoke(AnswerJoinRequestCommand $command): void
    {
        /** @var list<object> $events */
        $events = $this->timelines->take(
            $command->sessionId,
            fn (PartyTimeline $timeline, DateTimeImmutable $now): array => $this->answer($timeline, $now, $command),
        )->outcome;

        foreach ($events as $event) {
            $this->eventDispatcher->dispatch($event);
        }
    }

    /** @return list<object> the events to dispatch once the turn commits */
    private function answer(PartyTimeline $timeline, DateTimeImmutable $now, AnswerJoinRequestCommand $command): array
    {
        $session = $timeline->session();
        $sessionId = $session->getId();
        if (!$session->isHostedBy($command->hostUserId)) {
            throw new AccessDeniedException('Only the host may answer requests to join.');
        }
        if (!$session->isActive()) {
            throw new PartyRefusedException(PartyRefusal::Ended);
        }

        $userId = $this->guestList->named($command->userPublicId);
        $request = $this->guestList->pendingRequest($userId, $sessionId, $now)
            ?? throw new NotFoundException('No pending request to join from this user.');
        if (!$command->admit) {
            return [$this->guestList->decline($request, $now)];
        }

        if ($this->members->countLiveBySession($sessionId) >= min($session->getMaxMembers(), $this->limits->memberLimit())) {
            throw new PartyRefusedException(PartyRefusal::Full);
        }

        return $this->guestList->invite($timeline, $userId, $now);
    }
}
