<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\RenamePartyRoomCommand;
use App\Party\Application\Service\PartyRoomAccess;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Renames a party room for its owner. The rename holds the room's lock, so a deletion that
 * commits first leaves no room to rename, instead of the save storing it again.
 */
final readonly class RenamePartyRoomHandler
{
    public function __construct(
        private PartyRoomAccess $access,
        private PartyRoomRepositoryInterface $rooms,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return Uuid the room's ID
     *
     * @throws NotFoundException     when no party room has the public ID
     * @throws AccessDeniedException when the room is not the caller's
     * @throws InvalidInputException when the name is blank or longer than 100 characters
     */
    #[AsMessageHandler]
    public function __invoke(RenamePartyRoomCommand $command): Uuid
    {
        return $this->transaction->run(function () use ($command): Uuid {
            $room = PartyRoomAccess::requireOwner($this->access->lock($command->roomId), $command->ownerUserId);
            try {
                $room->rename($command->name);
            } catch (InvalidArgumentException $invalid) {
                throw new InvalidInputException($invalid->getMessage(), previous: $invalid);
            }
            $this->rooms->save($room);

            return $room->getId();
        });
    }
}
