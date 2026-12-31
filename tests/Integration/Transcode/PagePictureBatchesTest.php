<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Tests\Integration\MediaRuntimePersistenceHarness;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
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

    public function testABookWaitsInTheSameQueueAsThePagesAndIsOneStill(): void
    {
        $book = PagePictureBatch::ofBook(self::batch(9)->source);
        $this->web->admit(self::batch(17));
        $this->web->admit($book);

        self::assertSame([$book->key(), self::batch(17)->key()], array_map(static fn (PagePictureWork $work): string => $work->batch->key(), $this->media->pending(10)));
        self::assertEquals($book, $this->claim($book->key())->work->batch);
    }

    public function testABatchThatAReaderWaitsForGoesBeforeTheBatchesAhead(): void
    {
        $this->web->admit(self::batch(9));
        $this->web->admit(self::batch(17));
        $this->web->admit(self::batch(33, 40));
        self::assertSame([33, 9, 17], $this->waiting());

        $this->web->admit(self::batch(17, 20));

        self::assertSame([17, 33, 9], $this->waiting(), 'It keeps the time it has waited.');
        self::assertSame(20, $this->requestedPage(17));
        $this->web->admit(self::batch(17));
        self::assertSame(20, $this->requestedPage(17), 'Looking ahead takes nothing from a reader who waits.');
    }

    public function testBatchesOfReadersWhoLeftComeAfterThoseOfReadersWhoWaitTheLatestFirst(): void
    {
        $this->web->admit(self::batch(1));
        foreach ([9 => 40, 17 => 20, 25 => 60, 33 => 30] as $first => $secondsAgo) {
            $this->web->admit(self::batch($first, $first));
            $this->readerLeft($first, $secondsAgo);
        }
        $this->web->admit(self::batch(41, 41));
        self::assertSame([41, 17, 33, 9, 25, 1], $this->waiting());

        $this->web->watch(self::batch(9)->key());

        self::assertSame([9, 41, 17, 33, 25, 1], $this->waiting(), 'Its reader is back, and it was queued before the other.');
    }

    public function testAPageToReadIsClaimedBeforeTheOverviewThatWasAskedForEarlier(): void
    {
        $overview = static fn (int $page): PagePictureBatch => PagePictureBatch::around(new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000), 200, $page, 240);
        foreach ([1, 25, 49, 73] as $page) {
            $this->web->admit($overview($page));
        }
        $words = PagePictureBatch::around(new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000), 200, 5, null);
        $this->web->admit(self::batch(9));
        $this->web->admit(self::batch(1, 5));
        $this->web->admit($words);

        $order = array_map(static fn (PagePictureWork $work): string => $work->batch->key(), $this->media->pending(10));

        self::assertSame(
            [self::batch(1)->key(), '0123456789abcdef-words-1', $overview(1)->key(), $overview(25)->key(), $overview(49)->key(), $overview(73)->key(), self::batch(9)->key()],
            $order,
            'The batch ahead, for which nobody waits, stays the last.',
        );
        self::assertEquals($words, $this->media->pending(2)[1]->batch);
        $next = $this->media->pending(1)[0]->batch;
        self::assertSame([1600, 5], [$next->width, $this->claim($next->key())->work->batch->requestedPage]);
    }

    public function testAReaderKeepsThePageOfTheBatchOnlyWhileWaiting(): void
    {
        $this->web->admit(self::batch(9, 12));
        $this->web->admit(self::batch(9, 14));
        self::assertSame(12, $this->requestedPage(9));

        $this->readerLeft(9, 6);
        $this->web->admit(self::batch(9));
        self::assertSame(12, $this->requestedPage(9), 'Looking ahead asks for no page.');

        $this->readerLeft(9, 6);
        $this->web->admit(self::batch(9, 14));
        self::assertSame(14, $this->requestedPage(9));
    }

    public function testAQueuedBatchTakesOverTheFileAsTheLatestScanFoundIt(): void
    {
        $this->web->admit(self::batch(9, 12));
        $moved = new DocumentSource('/media/moved.pdf', '0123456789abcdef', 2000, 1_798_600_000);

        $this->web->admit(new PagePictureBatch($moved, 1600, 9, 16, null));

        self::assertEquals(new PagePictureBatch($moved, 1600, 9, 16, 12), $this->web->watch(self::batch(9)->key())?->batch);
        $claim = $this->claim(self::batch(9)->key());
        $this->web->admit(self::batch(9, 10));
        self::assertEquals($claim->work, $this->web->watch(self::batch(9)->key()), 'A job keeps the file that it draws.');
    }

    public function testBatchesThatNobodyAsksForAreRemoved(): void
    {
        foreach ([1 => 61, 9 => 59] as $first => $minutesAgo) {
            $this->web->admit(self::batch($first));
            $this->age($first, 'updated_at', $minutesAgo * 60);
        }
        foreach ([17 => 61, 25 => 59] as $first => $minutesAgo) {
            $this->web->admit(self::batch($first, $first));
            $this->age($first, 'updated_at', 7200);
            $this->readerLeft($first, $minutesAgo * 60);
        }
        foreach ([33 => 25, 41 => 23] as $first => $hoursAgo) {
            $this->web->admit(self::batch($first, $first));
            $this->media->fail($this->claim(self::batch($first)->key()), DocumentOutcome::Damaged);
            $this->age($first, 'updated_at', $hoursAgo * 3600);
        }
        $this->web->admit(self::batch(49, 49));
        $this->claim(self::batch(49)->key());
        $this->age(49, 'updated_at', 7200);
        $this->readerLeft(49, 7200);

        $this->media->removeAbandoned();

        self::assertSame([9, 25, 41, 49], $this->first->fetchFirstColumn('SELECT first_page FROM page_picture_batches ORDER BY first_page'));
    }

    public function testADrawnBatchLeavesNoRowAndCanBeAskedForAgain(): void
    {
        $this->web->admit(self::batch(9, 12));
        $claim = $this->claim(self::batch(9)->key());

        self::assertTrue($this->media->renew($claim));
        self::assertTrue($this->media->complete($claim));

        self::assertNull($this->web->watch(self::batch(9)->key()));
        self::assertFalse($this->media->renew($claim));
        $this->web->admit(self::batch(9, 9));
        self::assertCount(1, $this->media->pending(10));
    }

    public function testTheBatchOfADeadWorkerIsClaimedAgainAndItsOldClaimChangesNothing(): void
    {
        $this->web->admit(self::batch(9, 12));
        $dead = $this->claim(self::batch(9)->key());
        $this->loseLease();

        self::assertCount(1, $this->media->pending(10));
        $next = $this->media->claim(self::batch(9)->key(), $this->worker('b'));

        self::assertNotNull($next);
        self::assertSame($dead->work->generation + 1, $next->work->generation);
        self::assertFalse($this->media->renew($dead));
        self::assertFalse($this->media->complete($dead));
        self::assertFalse($this->media->defer($dead));
        self::assertFalse($this->media->fail($dead, DocumentOutcome::Damaged));
        self::assertTrue($this->media->renew($next));
    }

    public function testABatchThatEndsItsWorkerThreeTimesFailsAndNoReaderReopensIt(): void
    {
        $key = self::batch(9)->key();
        $this->web->admit(self::batch(9, 12));
        foreach (['a', 'b', 'c'] as $worker) {
            self::assertNotNull($this->media->claim($key, $this->worker($worker)));
            $this->loseLease();
        }

        self::assertNull($this->media->claim($key, $this->worker('d')));

        $failed = $this->web->watch($key);
        self::assertSame([true, null], [$failed?->failed, $failed?->outcome]);
        self::assertSame([], $this->media->pending(10));
        self::assertNotNull($failed);
        self::assertFalse($this->web->reopen($failed, self::batch(9, 12)), 'It would end the next worker, and the playback of everybody with it.');
        $this->age(9, 'updated_at', 25 * 3600);
        $this->media->removeAbandoned();
        self::assertNull($this->web->watch($key), 'After a day it can be tried again.');
    }

    public function testAnOrderlyEndForgetsTheWorkersThatDied(): void
    {
        $key = self::batch(9)->key();
        $this->web->admit(self::batch(9, 12));
        foreach (['a', 'b'] as $worker) {
            self::assertNotNull($this->media->claim($key, $this->worker($worker)));
            $this->loseLease();
        }
        self::assertTrue($this->media->defer($this->claim($key)));

        foreach (['a', 'b', 'c'] as $worker) {
            self::assertNotNull($this->media->claim($key, $this->worker($worker)));
            $this->loseLease();
        }
    }

    private function loseLease(): void
    {
        $this->first->executeStatement("UPDATE page_picture_batches SET lease_expires_at = clock_timestamp() - interval '1 second'");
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
        self::assertTrue($this->media->fail($this->claim($key), DocumentOutcome::LimitReached));
        $failed = $this->web->watch($key);

        self::assertTrue($failed?->failed);
        self::assertSame(DocumentOutcome::LimitReached, $failed->outcome);
        self::assertSame([], $this->media->pending(10));
        self::assertNull($this->media->claim($key, $this->worker()));
        $this->web->admit(self::batch(9, 14));
        self::assertTrue($this->web->watch($key)?->failed, 'An admission alone reopens nothing.');

        $moved = new PagePictureBatch(new DocumentSource('/media/moved.pdf', '0123456789abcdef', 2000, 1_798_600_000), 1600, 9, 16, 14);
        $this->readerLeft(9, 3600);
        self::assertTrue($this->web->reopen($failed, $moved));
        $this->web->admit(self::batch(17, 17));
        self::assertSame([9, 17], $this->waiting(), 'The reader who reopened it waits.');
        self::assertFalse($this->media->reopen($failed, self::batch(9, 10)), 'A second reader who saw the same failure.');
        self::assertEquals($moved, $this->web->watch($key)?->batch);

        self::assertTrue($this->media->fail($this->claim($key), null));
        self::assertFalse($this->web->reopen($failed, $moved), 'The failure of a later attempt.');
        self::assertNull($this->web->watch($key)?->outcome);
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

    private function requestedPage(int $first): ?int
    {
        return $this->web->watch(self::batch($first)->key())?->batch->requestedPage;
    }

    private function readerLeft(int $first, int $secondsAgo): void
    {
        $this->age($first, 'requested_at', $secondsAgo);
    }

    private function age(int $first, string $column, int $seconds): void
    {
        $this->first->executeStatement(
            "UPDATE page_picture_batches SET {$column} = clock_timestamp() - ? * interval '1 second' WHERE batch_key = ?",
            [$seconds, self::batch($first)->key()],
        );
    }

    private static function batch(int $first, ?int $requested = null): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000), 1600, $first, $first + 7, $requested);
    }
}
