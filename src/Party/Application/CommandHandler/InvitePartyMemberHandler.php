<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Lets the party's host invite a user to it. Inviting a user who is invited already changes
 * nothing. The invitation lifts a bar the host set, and admits the user's pending request to join;
 * a user an administrator removed stays out.
 *
 * The invite is a turn on the party and decides on the host as stored once its turn comes. The
 * user is resolved only after the caller is known to be the host, so a caller who is not learns
 * nothing about which users exist.
 */
final readonly class InvitePartyMemberHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws AccessDeniedException  when the caller is not the party's host
     * @throws NotFoundException      when no user has the named public ID
     * @throws InvalidInputException  when the host names themself
     * @throws PartyRefusedException  when an administrator removed the user from the party
     */
    #[AsMessageHandler]
    public function __invoke(InvitePartyMemberCommand $command): void
    {
        /** @var list<object> $events */
        $events = $this->timelines->take(
            $command->getSessionId(),
            fn (PartyTimeline $timeline, DateTimeImmutable $now): array => $this->invite($timeline, $now, $command),
        )->outcome;

        foreach ($events as $event) {
            $this->eventDispatcher->dispatch($event);
        }
    }

    /** @return list<object> the events to dispatch once the turn commits */
    private function invite(PartyTimeline $timeline, DateTimeImmutable $now, InvitePartyMemberCommand $command): array
    {
        $hostUserId = $command->getHostUserId();
        if (!$timeline->session()->isHostedBy($hostUserId)) {
            throw new AccessDeniedException('Only the host may manage the party\'s invitations.');
        }

        $userId = $this->guestList->named($command->getUserPublicId());
        if ($userId->equals($hostUserId)) {
            throw new InvalidInputException('The host cannot invite themself.');
        }

        return $this->guestList->invite($timeline, $userId, $now);
    }
}
