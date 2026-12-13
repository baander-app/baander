<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\ForgetPartyRoomMemberCommand;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Service\PartyRoomAccess;
use App\Party\Domain\Repository\PartyRoomMemberRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Takes a person off a party room's list for its owner. Forgetting a person the room does not
 * remember changes nothing. An invitation they hold to a party already running stays; the host
 * revokes it.
 */
final readonly class ForgetPartyRoomMemberHandler
{
    public function __construct(
        private PartyRoomAccess $access,
        private PartyRoomMemberRepositoryInterface $members,
        private PartyPublicIdentityPortInterface $identities,
    ) {
    }

    /**
     * @throws NotFoundException     when no party room has the public ID, or no user has the named one
     * @throws AccessDeniedException when the room is not the caller's
     */
    #[AsMessageHandler]
    public function __invoke(ForgetPartyRoomMemberCommand $command): void
    {
        $room = $this->access->owned($command->roomId, $command->ownerUserId);
        $this->members->forget($room->getId(), $this->identities->userId($command->userPublicId));
    }
}
