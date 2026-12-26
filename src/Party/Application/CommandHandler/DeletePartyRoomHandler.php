<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\DeletePartyRoomCommand;
use App\Party\Application\Service\PartyRoomAccess;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Shared\Application\Actor;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Deletes a party room, by its owner or by an administrator, with its remembered people and its
 * ended parties, so their recaps go too. A party running in the room plays on without it.
 *
 * The deletion locks the room's row and then its parties' rows, so a start in the room either
 * commits first, and its party is detached, or finds no room. The log and the record of
 * administrator actions name the administrator who deleted a room.
 */
final readonly class DeletePartyRoomHandler
{
    public function __construct(
        private PartyRoomAccess $access,
        private PartyRoomRepositoryInterface $rooms,
        private AdministratorActionsInterface $actions,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws NotFoundException     when no party room has the public ID
     * @throws AccessDeniedException when the caller neither owns the room nor deletes it as an administrator
     */
    #[AsMessageHandler]
    public function __invoke(DeletePartyRoomCommand $command): void
    {
        if ($command->byAdministrator) {
            $this->deleteAsAdministrator($command->roomId, $command->actorUserId?->toString() ?? Actor::CLI);

            return;
        }

        $this->transaction->run(function () use ($command): void {
            $room = $this->access->lock($command->roomId);
            PartyRoomAccess::requireOwner($room, $command->actorUserId ?? throw new AccessDeniedException('Only the room\'s owner manages it.'));
            $this->rooms->delete($room);
        });
    }

    /** @throws NotFoundException when no party room has the public ID */
    private function deleteAsAdministrator(PublicId $roomId, string $administrator): void
    {
        $this->transaction->run(function () use ($roomId, $administrator): void {
            $owner = $this->access->room($roomId)->getOwnerUserId();
            // Before the room's member rows, which the deletion of a member's account waits for after
            // it has locked the account.
            $this->actions->holdAccounts($administrator, $owner);
            $this->rooms->delete($this->access->lock($roomId));
            $this->actions->record(AdministratorAction::PartyRoomDeleted, $administrator, $owner, $roomId);
        });

        $this->logger->notice('An administrator deleted a party room.', [
            'actor' => $administrator,
            'room' => $roomId->toString(),
        ]);
    }
}
