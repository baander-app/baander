<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\RevokePartyInvitationCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\BarSource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Lets the party's host withdraw a user's invitation. For a user who has not joined, that is all:
 * no bar follows, so they may still ask to join. A member is removed, as by the host's removal:
 * their participation ends as a removal and a bar keeps them out until the host invites them
 * again. Revoking a user who holds neither changes nothing. A command that spares users who have
 * joined is refused for a member instead, so a host whose list is out of date throws nobody out.
 *
 * The revoke is a turn on the party, so a removal advances the revision and the room hears the
 * new member list, and MemberLeft leaves after the commit, once. The user is resolved only after
 * the caller is known to be the host, so a caller who is not learns nothing about which users
 * exist. The host cannot name themself, so the host role never stays with a removed member.
 */
final readonly class RevokePartyInvitationHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws AccessDeniedException  when the caller is not the party's host
     * @throws NotFoundException      when no user has the named public ID
     * @throws InvalidInputException  when the host names themself
     * @throws PartyRefusedException  when the user has joined and the command spares users who have
     */
    #[AsMessageHandler]
    public function __invoke(RevokePartyInvitationCommand $command): void
    {
        $this->timelines->take(
            $command->getSessionId(),
            fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $this->revoke($timeline, $now, $command),
        );
    }

    private function revoke(PartyTimeline $timeline, DateTimeImmutable $now, RevokePartyInvitationCommand $command): bool
    {
        $hostUserId = $command->getHostUserId();
        if (!$timeline->session()->isHostedBy($hostUserId)) {
            throw new AccessDeniedException('Only the host may manage the party\'s invitations.');
        }

        $userId = $this->guestList->named($command->getUserPublicId());
        if ($userId->equals($hostUserId)) {
            throw new InvalidInputException('The host cannot revoke their own invitation.');
        }

        if ($command->isUnlessJoined() && $timeline->member($userId)?->isMember() === true) {
            throw new PartyRefusedException(PartyRefusal::InviteeJoined);
        }

        return $this->guestList->remove($timeline, $userId, BarSource::RemovedByHost, $now);
    }
}
