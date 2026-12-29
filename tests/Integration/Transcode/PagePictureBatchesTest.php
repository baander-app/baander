<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Tests\Integration\MediaRuntimePersistenceHarness;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Infrastructure\Doctrine\PagePictureBatches;
use PHPUnit\Framework\TestCase;

/** The queue of page pictures on migrated PostgreSQL, with the web server and the worker on connections of their own. */
final class PagePictureBatchesTest extends TestCase
{
    use MediaRuntimePersistenceHarness {
        setUp as private prepareDatabase;
    }

    private PagePictureBatches $web;
    private PagePictureBatches $media;

    protected function setUp(): void
    {
        $this->prepareDatabase();
        $this->web = new PagePictureBatches($this->first);
        $this->media = new PagePictureBatches($this->second);
    }

    public function testTwoReadersOfOneBatchCauseOneJob(): void
    {
        $this->web->admit(self::batch(9, 12));
        new PagePictureBatches($this->second)->admit(self::batch(9, 10));

        self::assertEquals([new PagePictureWork(self::batch(9, 12), 0)], $this->media->pending(10));
        $claim = $this->claim(self::batch(9)->key());
        self::assertSame(12, $claim->work->batch->requestedPage);
        self::assertSame([], $this->web->pending(10));
        self::assertNull($this->web->claim(self::batch(9)->key(), $this->worker('b')));
    }

    public function testABatchThatAReaderWaitsForGoesBeforeTheBatchesAhead(): void
    {
        $this->web->admit(self::batch(9));
        $this->web->admit(self::batch(17));
        $this->web->admit(self::batch(33, 40));
        self::assertSame([33, 9, 17], $this->waiting());

        $this->web->admit(self::batch(17, 20));

        self::assertSame([17, 33, 9], $this->waiting(), 'It keeps the time it has waited.');
        self::assertSame(20, $this->web->find(self::batch(17)->key())?->batch->requestedPage);
        $this->web->admit(self::batch(17));
        self::assertSame(20, $this->web->find(self::batch(17)->key())->batch->requestedPage, 'Looking ahead takes nothing from a reader who waits.');
    }

    public function testADrawnBatchLeavesNoRowAndCanBeAskedForAgain(): void
    {
        $this->web->admit(self::batch(9, 12));
        $claim = $this->claim(self::batch(9)->key());

        self::assertTrue($this->media->renew($claim));
        self::assertTrue($this->media->complete($claim));

        self::assertNull($this->web->find(self::batch(9)->key()));
        self::assertFalse($this->media->renew($claim));
        $this->web->admit(self::batch(9, 9));
        self::assertCount(1, $this->media->pending(10));
    }

    public function testTheBatchOfADeadWorkerIsClaimedAgainAndItsOldClaimChangesNothing(): void
    {
        $this->web->admit(self::batch(9, 12));
        $dead = $this->claim(self::batch(9)->key());
        $this->first->executeStatement("UPDATE page_picture_batches SET lease_expires_at = clock_timestamp() - interval '1 second'");

        self::assertCount(1, $this->media->pending(10));
        $next = $this->media->claim(self::batch(9)->key(), $this->worker('b'));

        self::assertNotNull($next);
        self::assertSame($dead->work->generation + 1, $next->work->generation);
        self::assertFalse($this->media->renew($dead));
        self::assertFalse($this->media->complete($dead));
        self::assertFalse($this->media->defer($dead));
        self::assertFalse($this->media->fail($dead, PdfOutcome::Damaged));
        self::assertTrue($this->media->renew($next));
    }

    public function testAStoppedBatchIsQueuedAgain(): void
    {
        $this->web->admit(self::batch(9, 12));

        self::assertTrue($this->media->defer($this->claim(self::batch(9)->key())));

        self::assertSame([9], $this->waiting());
    }

    public function testAFailureStaysUntilOneReaderReopensIt(): void
    {
        $key = self::batch(9)->key();
        $this->web->admit(self::batch(9, 12));
        self::assertTrue($this->media->fail($this->claim($key), PdfOutcome::LimitReached));
        $failed = $this->web->find($key);

        self::assertTrue($failed?->failed);
        self::assertSame(PdfOutcome::LimitReached, $failed->outcome);
        self::assertSame([], $this->media->pending(10));
        self::assertNull($this->media->claim($key, $this->worker()));
        $this->web->admit(self::batch(9, 14));
        self::assertTrue($this->web->find($key)?->failed, 'An admission alone reopens nothing.');

        $moved = new PagePictureBatch('/media/moved.pdf', '0123456789abcdef', 1600, 9, 16, 14);
        self::assertTrue($this->web->reopen($failed, $moved));
        self::assertFalse($this->media->reopen($failed, self::batch(9, 10)), 'A second reader who saw the same failure.');
        self::assertEquals($moved, $this->web->find($key)?->batch);

        self::assertTrue($this->media->fail($this->claim($key), null));
        self::assertFalse($this->web->reopen($failed, $moved), 'The failure of a later attempt.');
        self::assertNull($this->web->find($key)?->outcome);
    }

    private function claim(string $key): PagePictureClaim
    {
        $claim = $this->media->claim($key, $this->worker());
        self::assertNotNull($claim);

        return $claim;
    }

    /** @return list<int> the first pages of the batches in the order they are drawn */
    private function waiting(): array
    {
        return array_map(static fn (PagePictureWork $work): int => $work->batch->firstPage, $this->media->pending(10));
    }

    private static function batch(int $first, ?int $requested = null): PagePictureBatch
    {
        return new PagePictureBatch('/media/a.pdf', '0123456789abcdef', 1600, $first, $first + 7, $requested);
    }
}
