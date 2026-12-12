<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\SyncPlaybackCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Answers a member's sync request with the party's position on its server-held timeline. */
final readonly class SyncPlaybackHandler
{
    public function __construct(
        private PartySessionPortInterface $sessionPort,
        private PartyMemberPortInterface $memberPort,
    ) {
    }

    /**
     * @throws AccessDeniedException when the caller is not a member of the party
     */
    #[AsMessageHandler]
    public function __invoke(SyncPlaybackCommand $command): float
    {
        $session = $this->sessionPort->findByUuid($command->getSessionId());
        if ($session === null || !$this->memberPort->isMember($command->getUserId(), $session->getId())) {
            throw new AccessDeniedException('Party membership required.');
        }

        return $session->getCurrentPosition();
    }
}
