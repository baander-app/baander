<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyParticipantState;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\ItemState;
use DateTimeImmutable;

/**
 * One turn on a locked party: its timeline, the database instant the turn reads, and the state
 * the turn started from, so closing it saves only what changed and knows whether members see a change.
 */
final class PartyTurn
{
    /** @var array<string, mixed> */
    public readonly array $visibleBefore;

    public readonly bool $activeBefore;

    private readonly SyncedPartySessionState $sessionBefore;

    /** @var array<string, PartyParticipantState> by participant ID */
    private array $participantsBefore = [];

    /** @var array<string, array{ItemState, int}> each item's state and place in the queue, by item ID */
    private array $itemsBefore = [];

    public function __construct(
        public readonly PartyTimeline $timeline,
        public readonly DateTimeImmutable $now,
    ) {
        $this->visibleBefore = $timeline->visibleState();
        $this->activeBefore = $timeline->session()->isActive();
        $this->sessionBefore = clone $timeline->session()->getState();
        foreach ($timeline->participations() as $participant) {
            $this->participantsBefore[$participant->getId()->toString()] = clone $participant->getState();
        }
        foreach ($timeline->items() as $item) {
            $this->itemsBefore[$item->getId()->toString()] = [$item->getItemState(), $item->getPosition()];
        }
    }

    /** Loose comparison, as for a participation: a read that settles nothing writes nothing. */
    public function sessionChanged(SyncedPartySession $session): bool
    {
        return $this->sessionBefore != $session->getState();
    }

    /** Loose comparison: the state holds value objects, equal when their values are. */
    public function participantChanged(PartyParticipant $participant): bool
    {
        $before = $this->participantsBefore[$participant->getId()->toString()] ?? null;

        return $before === null || $before != $participant->getState();
    }

    public function itemChanged(PartyItem $item): bool
    {
        return ($this->itemsBefore[$item->getId()->toString()] ?? null) !== [$item->getItemState(), $item->getPosition()];
    }
}
