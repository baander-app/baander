<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyCommandReceiptPortInterface;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Exception\NotAPartyMemberException;
use App\Party\Domain\Exception\PartyControlDeniedException;
use App\Party\Domain\Exception\PartyEndedException;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Runs turns on party timelines. A turn locks the party's row, reads the database clock,
 * settles everything due, applies its change, settles again at the same instant, schedules the
 * next deadline, advances the revision once when members see a change or the turn carried a
 * command, and saves what changed. Its events leave after the commit, except the completion of
 * an item played to its end, which the outbox captures in the turn's own transaction.
 */
final readonly class PartyTimelines
{
    public function __construct(
        private PartySessionPortInterface $sessions,
        private PartyMemberPortInterface $members,
        private PartyItemRepositoryInterface $items,
        private PartyClockPortInterface $clock,
        private PartyMediaDurationPortInterface $durations,
        private HostingEligibility $hosting,
        private PartyCommandReceiptPortInterface $receipts,
        private TransactionPortInterface $transaction,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * Takes one turn on the party in its own transaction. With a request ID the change is a
     * command: a request ID the party accepted before applies nothing and answers with the
     * revision that command produced. A refused change rolls the whole turn back.
     *
     * The lock order puts a user's row before a party's row, so a turn that locks a user row
     * takes that lock in `$first`, which runs in the transaction before the party's row is locked.
     *
     * @template T
     *
     * @param Closure(PartyTimeline, DateTimeImmutable): T $change
     * @param ?Closure(): void                            $first
     *
     * @return PartyTurnResult<T|null>
     *
     * @throws PartyNotFoundException when the party does not exist, or the user takes no live part in it
     * @throws PartyRefusedException  when the party has ended
     * @throws AccessDeniedException  when the change needs control of playback or the host role the user lacks
     */
    public function take(Uuid $sessionId, Closure $change, ?Uuid $requestId = null, ?Closure $first = null): PartyTurnResult
    {
        try {
            [$result, $events] = $this->transaction->run(function () use ($sessionId, $change, $requestId, $first): array {
                if ($first !== null) {
                    $first();
                }

                return $this->turn($sessionId, $change, $requestId);
            });
        } catch (PartyEndedException) {
            throw new PartyRefusedException(PartyRefusal::Ended);
        } catch (NotAPartyMemberException) {
            throw new PartyNotFoundException();
        } catch (PartyControlDeniedException $denied) {
            throw new AccessDeniedException($denied->getMessage(), $denied);
        }

        foreach ($events as $event) {
            $this->events->dispatch($event);
        }

        return $result;
    }

    /**
     * Takes one turn on the party inside the caller's open transaction, for a change another
     * context's transaction makes, and dispatches none of the events a turn sends after its commit:
     * that transaction can still roll back, so the live room learns of the change from the
     * committed revision instead. The completion of an item that ends in the turn still goes to the
     * outbox, in that transaction, and rolls back with it.
     *
     * @template T
     *
     * @param Closure(PartyTimeline, DateTimeImmutable): T $change
     *
     * @return PartyTurnResult<T|null>
     *
     * @throws PartyNotFoundException when the party does not exist
     */
    public function takeWithinTransaction(Uuid $sessionId, Closure $change): PartyTurnResult
    {
        [$result] = $this->turn($sessionId, $change, null);

        return $result;
    }

    /**
     * The party as a turn now would leave it, for a read that must not wait for a turn: the party,
     * its members and its queue are read as committed, without the row lock, and settled in memory
     * at the database clock's now. Nothing is saved, the revision stays and no event is
     * dispatched, so a turn stores what fell due later.
     *
     * Each read is its own READ COMMITTED statement, so a turn can commit between them. The party
     * is read last: an end that commits after the members were read is then read as stored, with
     * whether an administrator ended it, and settle() leaves the ended party as it is. Read first,
     * the party would still be running beside members the end took out, and settle() would end it
     * again in memory as a party nobody is left in.
     *
     * @return PartyTurnResult<null>
     *
     * @throws PartyNotFoundException when the party does not exist
     */
    public function observe(Uuid $sessionId): PartyTurnResult
    {
        $members = $this->members->findMembersBySession($sessionId);
        $items = $this->items->findBySession($sessionId);
        $session = $this->sessions->findFreshByUuid($sessionId) ?? throw new PartyNotFoundException();
        $timeline = $this->timeline($session, $members, $items);
        $now = $this->clock->now();
        $timeline->settle($now);

        return new PartyTurnResult($session, $timeline->members(), $now);
    }

    /** The database clock's instant now, on which every party timeline runs. */
    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * Records on a party that no turn has locked yet, such as one being created, the instant at
     * which anything about it next falls due.
     *
     * @param list<PartyParticipant> $members
     * @param list<PartyItem>        $items
     */
    public function schedule(SyncedPartySession $session, array $members, array $items): void
    {
        $session->scheduleDeadline($this->timeline($session, $members, $items)->deadline());
    }

    /**
     * @param Closure(PartyTimeline, DateTimeImmutable): mixed $change
     *
     * @return array{PartyTurnResult<mixed>, list<object>}
     */
    private function turn(Uuid $sessionId, Closure $change, ?Uuid $requestId): array
    {
        $session = $this->sessions->lockByUuid($sessionId) ?? throw new PartyNotFoundException();
        $turn = new PartyTurn(
            $this->timeline($session, $this->members->findMembersBySession($sessionId), $this->items->findBySession($sessionId)),
            $this->clock->now(),
        );
        $turn->timeline->settle($turn->now);

        $revision = $requestId === null ? null : $this->receipts->revisionOf($sessionId, $requestId);
        $replayed = $revision !== null;
        $outcome = $replayed ? null : $change($turn->timeline, $turn->now);
        $commanded = $requestId !== null && !$replayed;
        $events = $this->close($turn, $commanded);
        if ($commanded) {
            $revision = $session->getRevision();
            $this->receipts->record($sessionId, $requestId, $revision, $turn->now);
        }
        // Captured with the item's end, so history is written exactly when that end commits.
        foreach ($turn->timeline->completed() as $completed) {
            $this->events->dispatch($completed);
        }

        return [
            new PartyTurnResult($session, $turn->timeline->members(), $turn->now, $outcome, $revision, $replayed),
            $events,
        ];
    }

    /** @return list<object> the events to dispatch once the turn commits */
    private function close(PartyTurn $turn, bool $commanded): array
    {
        $timeline = $turn->timeline;
        $session = $timeline->session();
        $timeline->settle($turn->now);
        $session->scheduleDeadline($timeline->deadline());

        $changed = $commanded || $timeline->visibleState() !== $turn->visibleBefore;
        if ($changed) {
            $session->advanceRevision();
        }

        if ($turn->sessionChanged($session)) {
            $this->sessions->save($session);
        }
        foreach ($timeline->participations() as $participant) {
            if ($turn->participantChanged($participant)) {
                $this->members->save($participant);
            }
        }
        $changedItems = array_filter($timeline->items(), $turn->itemChanged(...));
        usort($changedItems, PartyItem::compareTitles(...));
        foreach ($changedItems as $item) {
            $this->items->save($item);
        }

        $events = array_map(
            static fn (Uuid $userId): MemberLeft => new MemberLeft(sessionId: $session->getId(), userId: $userId),
            $timeline->departed(),
        );
        // The room of a party that had ended before the turn is closed: nobody follows its timeline.
        if ($changed && $turn->activeBefore) {
            $events[] = PartyTimelineChanged::of($session, $turn->now);
        }
        if ($turn->activeBefore && !$session->isActive()) {
            $events[] = new PartySessionEnded(sessionId: $session->getId(), hostUserId: $session->getHostUserId());
        }

        return $events;
    }

    /**
     * @param list<PartyParticipant> $members
     * @param list<PartyItem>        $items
     */
    private function timeline(SyncedPartySession $session, array $members, array $items): PartyTimeline
    {
        return new PartyTimeline(
            $session,
            $members,
            $items,
            $this->durationOf(...),
            $this->hosting->mayHost(...),
        );
    }

    private function durationOf(PartyItem $item): ?float
    {
        $media = $item->getMediaId();

        return $media === null ? null : $this->durations->duration($item->getMediaKind(), $media);
    }
}
