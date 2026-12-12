<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain;

use App\Party\Domain\Event\PartyItemCompleted;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Which items a turn records as played to their end, and for whom. Instants are seconds from
 * 18:00:00 UTC. Anna hosts and joins at 0 s, Ben at 1 s and Cleo at 2 s; each report renews the
 * reporter's lease for 60 s. The host starts the first of two 100 s items at 10 s, once every
 * member has loaded it, so it ends at 110 s.
 */
final class PartyItemCompletionTest extends TestCase
{
    private const string ORIGIN = '2026-12-12 18:00:00.000000';

    private SyncedPartySession $session;
    /** @var array<string, Uuid> by name */
    private array $users = [];
    /** @var list<PartyItem> */
    private array $items = [];
    private PartyTimeline $timeline;

    public function testAnItemThatPlaysToItsEndIsRecordedWithTheMembersFollowingIt(): void
    {
        $this->party(PartyKind::WatchParty);
        $this->startFirstItem();
        $this->report('anna', 60.0);
        $this->report('ben', 60.0);
        $this->report('cleo', 60.0);
        $this->timeline->steer($this->users['cleo'], PartyAction::StepOut, $this->at(70.0));

        $this->timeline->settle($this->at(115.0));

        $completed = $this->timeline->completed();
        self::assertCount(1, $completed);
        self::assertTrue($completed[0]->getItemId()->equals($this->items[0]->getId()));
        self::assertTrue($completed[0]->getVideoId()?->equals($this->items[0]->getMediaId()));
        self::assertNull($completed[0]->getSongId());
        self::assertTrue($completed[0]->getSessionId()->equals($this->session->getId()));
        self::assertSame($this->names(['anna', 'ben']), $this->namesOf($completed[0]), 'Cleo had stepped out.');
        self::assertEquals($this->at(110.0), $completed[0]->occurredAt(), 'The item ended at its own instant, not when the turn ran.');
    }

    public function testAMemberWhoIsAwayWhenTheItemEndsIsNotAmongItsFollowers(): void
    {
        $this->party(PartyKind::WatchParty);
        $this->startFirstItem();
        // Ben's last report was at 10 s, so his lease ran out at 70 s.
        $this->report('anna', 60.0);
        $this->report('cleo', 60.0);

        $this->timeline->settle($this->at(110.0));

        self::assertSame(MemberState::Away, $this->timeline->member($this->users['ben'])?->getMemberState());
        self::assertSame($this->names(['anna', 'cleo']), $this->namesOf($this->onlyCompletion()));
    }

    public function testAJamSongIsRecordedBySong(): void
    {
        $this->party(PartyKind::Jam);
        $this->startFirstItem();
        $this->report('anna', 60.0);

        $this->timeline->settle($this->at(110.0));

        $completed = $this->onlyCompletion();
        self::assertTrue($completed->getSongId()?->equals($this->items[0]->getMediaId()));
        self::assertNull($completed->getVideoId());
        self::assertSame($this->names(['anna']), $this->namesOf($completed));
    }

    public function testAnItemWithoutALengthIsRecordedWhenAFollowingMemberReportsItsEnd(): void
    {
        $this->party(PartyKind::Jam, duration: null);
        $this->startFirstItem();

        $this->report('ben', 40.0, ended: true);

        $completed = $this->onlyCompletion();
        self::assertEquals($this->at(40.0), $completed->occurredAt());
        self::assertSame($this->names(['anna', 'ben', 'cleo']), $this->namesOf($completed));
    }

    public function testAnItemLeftBeforeItsEndIsNotRecorded(): void
    {
        $this->party(PartyKind::WatchParty);
        $this->startFirstItem();

        $this->timeline->steer($this->users['anna'], PartyAction::Skip, $this->at(50.0));
        $this->timeline->end($this->users['anna'], $this->at(55.0));
        $this->timeline->settle($this->at(200.0));

        self::assertSame([], $this->timeline->completed());
    }

    public function testAnItemNobodyFollowsAtItsEndIsNotRecorded(): void
    {
        $this->party(PartyKind::WatchParty);
        $this->startFirstItem();
        $this->report('anna', 60.0);
        $this->timeline->steer($this->users['anna'], PartyAction::StepOut, $this->at(61.0));

        // Ben's and Cleo's leases ran out at 70 s; Anna plays on her own.
        $this->timeline->settle($this->at(110.0));

        self::assertSame([], $this->timeline->completed());
    }

    private function party(PartyKind $kind, ?float $duration = 100.0): void
    {
        $this->users = ['anna' => Uuid::v4(), 'ben' => Uuid::v4(), 'cleo' => Uuid::v4()];
        $this->session = SyncedPartySession::create($this->users['anna'], $kind);
        $this->items = [
            PartyItem::queue($this->session, $kind->media(), Uuid::v4(), $this->users['anna'], 0),
            PartyItem::queue($this->session, $kind->media(), Uuid::v4(), $this->users['ben'], 1),
        ];
        $this->session->cue($this->items[0], $this->at(0.0));
        $members = [];
        foreach (array_keys($this->users) as $joined => $name) {
            $members[] = PartyParticipant::join($this->users[$name], $this->session->getId(), $this->at((float) $joined));
        }

        $this->timeline = new PartyTimeline(
            $this->session,
            $members,
            $this->items,
            static fn (PartyItem $item): ?float => $duration,
            static fn (Uuid $user): bool => true,
        );
    }

    /** Every member loads the first item at 10 s, and the host starts it then. */
    private function startFirstItem(): void
    {
        foreach (array_keys($this->users) as $name) {
            $this->report($name, 10.0, loaded: true);
        }
        $this->timeline->steer($this->users['anna'], PartyAction::Start, $this->at(10.0));
        $this->timeline->settle($this->at(10.0));
    }

    private function report(string $name, float $at, bool $loaded = false, bool $ended = false): void
    {
        $this->timeline->settle($this->at($at));
        $this->timeline->report(
            $this->users[$name],
            $name . '-laptop',
            $this->at($at),
            $this->items[0]->getPublicId(),
            SyncHealth::InSync,
            $this->session->positionAt($this->at($at)),
            0.0,
            $loaded,
            $ended,
        );
        $this->timeline->settle($this->at($at));
    }

    private function onlyCompletion(): PartyItemCompleted
    {
        $completed = $this->timeline->completed();
        self::assertCount(1, $completed);

        return $completed[0];
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> the user IDs of the named members, sorted
     */
    private function names(array $names): array
    {
        $ids = array_map(fn (string $name): string => $this->users[$name]->toString(), $names);
        sort($ids);

        return $ids;
    }

    /** @return list<string> the user IDs the completion names, sorted */
    private function namesOf(PartyItemCompleted $completed): array
    {
        $ids = array_map(static fn (Uuid $id): string => $id->toString(), $completed->getFollowerIds());
        sort($ids);

        return $ids;
    }

    private function at(float $seconds): DateTimeImmutable
    {
        $origin = new DateTimeImmutable(self::ORIGIN, new DateTimeZone('UTC'));

        return DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $origin->format('U') + $seconds))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
