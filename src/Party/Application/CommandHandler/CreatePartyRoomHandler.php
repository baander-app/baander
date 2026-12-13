<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartyRoomCommand;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Opens a party room for a user who may host parties. The owner's row is locked FOR SHARE before
 * the room is stored, as a party's start locks it, so a disable or delete of the account in
 * progress is waited for and the room refused, where the insert would otherwise fail on its
 * foreign key.
 */
final readonly class CreatePartyRoomHandler
{
    public function __construct(
        private PartyRoomRepositoryInterface $rooms,
        private HostingEligibility $hosting,
        private PartyUserLockPortInterface $userLocks,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return Uuid the new room's ID
     *
     * @throws PartyRefusedException when the user may not host parties
     * @throws InvalidInputException when the name is blank or longer than 100 characters
     * @throws AccessDeniedException when the user's account was disabled or deleted meanwhile
     */
    #[AsMessageHandler]
    public function __invoke(CreatePartyRoomCommand $command): Uuid
    {
        if (!$this->hosting->mayHost($command->ownerUserId)) {
            throw new PartyRefusedException(PartyRefusal::MayNotHost);
        }
        try {
            $room = PartyRoom::open($command->ownerUserId, $command->name);
        } catch (InvalidArgumentException $invalid) {
            throw new InvalidInputException($invalid->getMessage(), previous: $invalid);
        }

        $this->transaction->run(function () use ($room): void {
            if (!$this->userLocks->holdForJoin($room->getOwnerUserId())) {
                throw new AccessDeniedException('This account cannot open party rooms.');
            }
            $this->rooms->save($room);
        });

        return $room->getId();
    }
}
