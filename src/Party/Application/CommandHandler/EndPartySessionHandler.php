<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The host ends the party at the database instant of the turn; every live participation ends
 * with it, and PartySessionEnded leaves after the commit. A party that has ended stays as it is.
 */
final readonly class EndPartySessionHandler
{
    public function __construct(
        private PartyTimelines $timelines,
    ) {
    }

    /**
     * @throws AccessDeniedException when the caller is not the party's host
     */
    #[AsMessageHandler]
    public function __invoke(EndPartySessionCommand $command): void
    {
        try {
            $this->timelines->take(
                $command->getSessionId(),
                static function (PartyTimeline $timeline, DateTimeImmutable $now) use ($command): void {
                    $timeline->end($command->getUserId(), $now);
                },
            );
        } catch (PartyNotFoundException) {
            // A party that does not exist has nothing to end.
        }
    }
}
