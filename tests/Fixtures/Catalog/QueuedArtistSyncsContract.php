<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Port\QueuedArtistSyncsInterface;
use App\Shared\Application\Port\QueuedJobWorkInterface;
use App\Shared\Domain\Model\Uuid;

/** What every store of the artist sync marks does. The due times allow for a clock that runs during the test. */
trait QueuedArtistSyncsContract
{
    private const string MBID = 'b1e26560-60e5-4236-bbdb-9aa5a8d5ee19';
    private const int SPACING_MS = 2_000;
    private const int GRACE_SECONDS = 86_400;
    private const int PAUSE_MS = 300_000;

    abstract private function syncs(): QueuedArtistSyncsInterface&QueuedJobWorkInterface;

    public function testSyncsFallDueOneStepApartAndTheFirstAtOnce(): void
    {
        $delays = array_map(fn (): ?int => $this->reserve(Uuid::v7()), range(1, 3));

        self::assertSame(0, $delays[0]);
        self::assertEqualsWithDelta(2_000, $delays[1], 50);
        self::assertEqualsWithDelta(4_000, $delays[2], 50);
    }

    public function testAQueuedArtistIsNotReservedAgainUntilItsMarkIsCleared(): void
    {
        $artistId = Uuid::v7();

        self::assertNotNull($this->reserve($artistId));
        self::assertNull($this->reserve($artistId));
        self::assertNull($this->reserve($artistId, Uuid::v7()));

        $this->syncs()->clearQueued($artistId, null);

        self::assertNotNull($this->reserve($artistId));
    }

    public function testAnArtistAnsweredAboutItsIdIsNotReservedButIsForAnotherId(): void
    {
        $artistId = Uuid::v7();
        $this->syncs()->markAnswered($artistId, strtoupper(self::MBID), 30 * 86_400);

        self::assertTrue($this->syncs()->isAnswered($artistId, self::MBID));
        self::assertNull($this->reserve($artistId));
        self::assertNotNull($this->syncs()->reserve($artistId, '2b1d4a4e-7c0f-4d6e-9a1b-3c5d7e9f1a02', null, self::SPACING_MS, self::GRACE_SECONDS));
        self::assertFalse($this->syncs()->isAnswered(Uuid::v7(), self::MBID));
    }

    public function testAPauseHoldsBackOnlyTheSyncThatPauses(): void
    {
        [$first, $second] = [Uuid::v7(), Uuid::v7()];
        $this->reserve($first);
        $this->reserve($second);

        self::assertEqualsWithDelta(self::PAUSE_MS, $this->reserveAgain($first), 50);
        self::assertEqualsWithDelta(self::PAUSE_MS + 2_000, $this->reserveAgain($second), 50, 'Paused syncs keep their distance.');
        self::assertEqualsWithDelta(4_000, $this->reserve(Uuid::v7()), 50, 'A sync queued later waits behind the queue, not the pause.');
        self::assertNull($this->reserve($first), 'The artist stays queued.');
    }

    public function testASyncWhosePauseEndsWithinTheQueueJoinsItsEnd(): void
    {
        $paused = Uuid::v7();
        $this->reserve($paused);
        $this->reserve(Uuid::v7());

        self::assertEqualsWithDelta(4_000, $this->syncs()->reserveAgain($paused, null, 1_000, self::SPACING_MS, self::GRACE_SECONDS), 50);
        self::assertEqualsWithDelta(6_000, $this->reserve(Uuid::v7()), 50);
    }

    public function testCancellingARunSetsTheSharedDueTimesBackToNow(): void
    {
        $runId = Uuid::v7();
        $paused = Uuid::v7();
        foreach ([$paused, Uuid::v7(), Uuid::v7()] as $artistId) {
            $this->reserve($artistId, $runId);
        }
        $this->reserveAgain($paused, $runId);

        $this->syncs()->markRunCancelled($runId, 90);

        self::assertTrue($this->syncs()->isRunCancelled($runId));
        self::assertFalse($this->syncs()->isRunCancelled(Uuid::v7()));
        self::assertSame(0, $this->reserve(Uuid::v7()));
        self::assertEqualsWithDelta(self::PAUSE_MS, $this->reserveAgain(Uuid::v7()), 50);
    }

    public function testAnotherProducerTakesOverTheArtistOfACancelledRun(): void
    {
        [$artistId, $cancelled, $next] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        $this->reserve($artistId, $cancelled);
        $this->syncs()->markRunCancelled($cancelled, 90);

        self::assertNotNull($this->reserve($artistId, $next));
        self::assertNull($this->reserve($artistId, $next), 'The artist is queued by the next run.');

        $this->syncs()->clearQueued($artistId, $cancelled);
        self::assertNull($this->reserve($artistId), 'The end of the cancelled sync leaves the mark of the next one.');

        $this->syncs()->clearQueued($artistId, $next);
        self::assertNotNull($this->reserve($artistId));
    }

    public function testCancellingAFinishedJobCancelsItsRunAndSetsTheSharedDueTimeBackToNow(): void
    {
        $runId = Uuid::v7();
        $this->reserve(Uuid::v7(), $runId);
        $this->reserve(Uuid::v7(), $runId);
        $this->syncs()->recordJobRun('sync-job', $runId, 90);

        self::assertTrue($this->syncs()->hasQueuedWork('sync-job'));
        self::assertFalse($this->syncs()->hasQueuedWork('other-job'));
        self::assertTrue($this->syncs()->cancelQueuedWork('sync-job'));
        self::assertFalse($this->syncs()->cancelQueuedWork('other-job'));

        self::assertTrue($this->syncs()->isRunCancelled($runId));
        self::assertSame(0, $this->reserve(Uuid::v7()));
    }

    private function reserve(Uuid $artistId, ?Uuid $runId = null): ?int
    {
        return $this->syncs()->reserve($artistId, self::MBID, $runId, self::SPACING_MS, self::GRACE_SECONDS);
    }

    private function reserveAgain(Uuid $artistId, ?Uuid $runId = null): int
    {
        return $this->syncs()->reserveAgain($artistId, $runId, self::PAUSE_MS, self::SPACING_MS, self::GRACE_SECONDS);
    }
}
