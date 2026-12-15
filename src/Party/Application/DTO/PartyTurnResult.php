<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use DateTimeImmutable;

/**
 * The party as one turn left it, or as an observation settled it without saving, at the database
 * instant the turn or the observation read.
 *
 * @template-covariant T
 */
final readonly class PartyTurnResult
{
    /**
     * @param list<PartyParticipant> $members         the live participants, and those whose participation ended with the party
     * @param T                      $outcome         what the turn's change answered; null when a replayed command applied nothing
     * @param ?int                   $commandRevision the revision the turn's command produced, or produced when it was first accepted; null for a turn without a command
     * @param bool                   $replayed        whether the command's request ID was accepted before, so this turn applied nothing of it
     */
    public function __construct(
        public SyncedPartySession $session,
        public array $members,
        public DateTimeImmutable $observedAt,
        public mixed $outcome = null,
        public ?int $commandRevision = null,
        public bool $replayed = false,
    ) {
    }
}
