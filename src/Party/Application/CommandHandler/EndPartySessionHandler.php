<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Exception\PartyControlDeniedException;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The host, or an administrator, ends the party at the database instant of the turn; every live
 * participation ends with it, and PartySessionEnded leaves after the commit. A party that has
 * ended stays as it is. The log and the record of administrator actions name the administrator who
 * ended a running party; the party stores only that an administrator ended it, and its members are
 * told no more.
 */
final readonly class EndPartySessionHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private AdministratorActionsInterface $actions,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when a caller who is not an administrator does not host the party
     */
    #[AsMessageHandler]
    public function __invoke(EndPartySessionCommand $command): void
    {
        try {
            $turn = $this->timelines->take(
                $command->getSessionId(),
                fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $this->end($timeline, $now, $command),
            );
        } catch (PartyNotFoundException) {
            // A party that does not exist has nothing to end.
            return;
        }

        if ($command->isByAdministrator() && $turn->outcome === true) {
            $this->logger->notice('An administrator ended a party.', [
                'actor' => self::administrator($command),
                'party' => $turn->session->getPublicId()->toString(),
            ]);
        }
    }

    /** @return bool whether the party was running when the change applied */
    private function end(PartyTimeline $timeline, DateTimeImmutable $now, EndPartySessionCommand $command): bool
    {
        $session = $timeline->session();
        $running = $session->isActive();
        if (!$command->isByAdministrator()) {
            $timeline->end($command->getUserId() ?? throw PartyControlDeniedException::host(), $now);

            return $running;
        }

        if ($running) {
            $this->actions->record(AdministratorAction::PartyEnded, self::administrator($command), $session->getHostUserId(), $session->getPublicId());
        }
        $timeline->endByAdministrator($now);

        return $running;
    }

    private static function administrator(EndPartySessionCommand $command): string
    {
        return $command->getUserId()?->toString() ?? Actor::CLI;
    }
}
