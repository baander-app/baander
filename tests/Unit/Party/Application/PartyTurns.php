<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application;

use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyCommandReceiptPortInterface;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyItemState;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The parts of a party turn that the handler tests do not watch, kept in memory: the party
 * clock stands at `$now` until a test moves it, the catalogue knows the lengths in
 * `$durations` and no other, command receipts sit in `$receipts`, and the queue's items are
 * stored as copies, so only what a turn saves is stored.
 */
final class PartyTurns
{
    /** @var array<string, float> catalogue lengths in seconds, by media ID */
    public array $durations = [];
    /** @var array<string, int> the revision each accepted command produced, by party and request ID */
    public array $receipts = [];
    /** @var array<string, PartyItem> by item ID */
    private array $items = [];

    public function __construct(public DateTimeImmutable $now)
    {
    }

    /** Builds the turn service over the given ports and the in-memory rest. */
    public function timelines(
        PartySessionPortInterface $sessions,
        PartyMemberPortInterface $members,
        TransactionPortInterface $transaction,
        EventDispatcherInterface $events,
        HostingEligibility $hosting,
    ): PartyTimelines {
        return new PartyTimelines(
            $sessions,
            $members,
            $this->itemStore(),
            $this->clock(),
            $this->catalogue(),
            $hosting,
            $this->receiptStore(),
            $transaction,
            $events,
        );
    }

    /** Stores the item as it is now, outside the code under test. */
    public function putItem(PartyItem $item): void
    {
        $this->items[$item->getId()->toString()] = PartyItem::reconstitute(clone $item->getState());
    }

    /** The stored item, read outside the code under test. */
    public function storedItem(Uuid $itemId): ?PartyItem
    {
        $item = $this->items[$itemId->toString()] ?? null;

        return $item === null ? null : PartyItem::reconstitute(clone $item->getState());
    }

    /** Moves the party clock by the seconds, to the microsecond. */
    public function advance(float $seconds): DateTimeImmutable
    {
        return $this->now = $this->now->modify(sprintf('+%d microseconds', (int) round($seconds * 1_000_000)));
    }

    private function clock(): PartyClockPortInterface
    {
        return new class ($this) implements PartyClockPortInterface {
            public function __construct(private readonly PartyTurns $turns)
            {
            }

            public function now(): DateTimeImmutable
            {
                return $this->turns->now;
            }
        };
    }

    private function catalogue(): PartyMediaDurationPortInterface
    {
        $durations = &$this->durations;

        return new class ($durations) implements PartyMediaDurationPortInterface {
            /** @param array<string, float> $durations */
            public function __construct(private array &$durations)
            {
            }

            public function duration(MediaKind $kind, Uuid $mediaId): ?float
            {
                return $this->durations[$mediaId->toString()] ?? null;
            }
        };
    }

    private function receiptStore(): PartyCommandReceiptPortInterface
    {
        $receipts = &$this->receipts;

        return new class ($receipts) implements PartyCommandReceiptPortInterface {
            /** @param array<string, int> $receipts */
            public function __construct(private array &$receipts)
            {
            }

            public function revisionOf(Uuid $sessionId, Uuid $requestId): ?int
            {
                return $this->receipts[$sessionId->toString() . '/' . $requestId->toString()] ?? null;
            }

            public function record(Uuid $sessionId, Uuid $requestId, int $revision, DateTimeImmutable $at): void
            {
                $this->receipts[$sessionId->toString() . '/' . $requestId->toString()] = $revision;
            }
        };
    }

    private function itemStore(): PartyItemRepositoryInterface
    {
        $items = &$this->items;

        return new class ($items) implements PartyItemRepositoryInterface {
            /** @param array<string, PartyItem> $items */
            public function __construct(private array &$items)
            {
            }

            public function save(PartyItem $item): void
            {
                $this->items[$item->getId()->toString()] = PartyItem::reconstitute(clone $item->getState());
            }

            public function remove(PartyItem $item): void
            {
                unset($this->items[$item->getId()->toString()]);
            }

            public function findBySession(Uuid $sessionId): array
            {
                $items = array_filter($this->items, static fn (PartyItem $item): bool => $item->getSessionId()->equals($sessionId));
                usort($items, static fn (PartyItem $a, PartyItem $b): int => $a->getPosition() <=> $b->getPosition());

                return array_map(static fn (PartyItem $item): PartyItem => PartyItem::reconstitute(clone $item->getState()), $items);
            }

            public function clearAdder(Uuid $userId): void
            {
                foreach ($this->items as $key => $item) {
                    if ($item->getAddedBy()?->equals($userId) === true) {
                        $state = $item->getState();
                        $this->items[$key] = PartyItem::reconstitute(new PartyItemState(
                            id: $state->id,
                            sessionId: $state->sessionId,
                            position: $state->position,
                            mediaKind: $state->mediaKind,
                            mediaId: $state->mediaId,
                            state: $state->state,
                            addedBy: null,
                            addedAt: $state->addedAt,
                            publicId: $state->publicId,
                            snapshot: $state->snapshot,
                        ));
                    }
                }
            }
        };
    }
}
