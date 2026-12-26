<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\BarSource;
use App\Shared\Application\Actor;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Takes a member out of a party: their invitation is withdrawn, their participation ends as a
 * removal, a bar keeps them out and their devices are told why. The host's removal is lifted by
 * the host's next invitation; an administrator's is final. Naming a user who is not a member
 * withdraws their invitation and bars nobody.
 *
 * The removal is a turn on the party, so the standing rules pass the host role on after an
 * administrator removes the host, the revision advances and the room hears the new member list.
 * The user is resolved only after the caller is known to be the host, so a caller who is not
 * learns nothing about which users exist. The log and the record of administrator actions name the
 * administrator who removed a user; the user and the party are told only that an administrator did.
 */
final readonly class RemovePartyMemberHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
        private AdministratorActionsInterface $actions,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The host naming themself is refused with an InvalidInputException.
     *
     * @throws PartyNotFoundException when the party does not exist
     * @throws AccessDeniedException  when the caller is neither the party's host nor an administrator
     * @throws NotFoundException      when no user has the named public ID
     */
    #[AsMessageHandler]
    public function __invoke(RemovePartyMemberCommand $command): void
    {
        $turn = $this->timelines->take(
            $command->sessionId,
            fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $this->remove($timeline, $now, $command),
        );

        if ($command->byAdministrator) {
            $this->logger->notice('An administrator removed a user from a party.', [
                'actor' => self::administrator($command),
                'party' => $turn->session->getPublicId()->toString(),
                'user' => $command->userPublicId->toString(),
                'member' => $turn->outcome === true,
            ]);
        }
    }

    /** @return bool whether the user was a member */
    private function remove(PartyTimeline $timeline, DateTimeImmutable $now, RemovePartyMemberCommand $command): bool
    {
        if ($command->byAdministrator) {
            $userId = $this->guestList->named($command->userPublicId);
            $member = $this->guestList->remove($timeline, $userId, BarSource::RemovedByAdministrator, $now);
            $this->actions->record(AdministratorAction::PartyMemberRemoved, self::administrator($command), $userId, $timeline->session()->getPublicId(), ['member' => $member]);

            return $member;
        }

        $host = $command->actorUserId;
        if ($host === null || !$timeline->session()->isHostedBy($host)) {
            throw new AccessDeniedException('Only the host may remove members.');
        }

        $userId = $this->guestList->named($command->userPublicId);
        if ($userId->equals($host)) {
            throw new InvalidInputException('The host cannot remove themself. Leave the party instead.');
        }

        return $this->guestList->remove($timeline, $userId, BarSource::RemovedByHost, $now);
    }

    private static function administrator(RemovePartyMemberCommand $command): string
    {
        return $command->actorUserId?->toString() ?? Actor::CLI;
    }
}
