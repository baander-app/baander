<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Tests\Integration\MediaRuntimePersistenceHarness;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureDemand;
use App\Transcode\Application\DTO\PagePictureRequest;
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

    public function testTwoReadersOfOneBatchCauseOneJobThatKnowsBoth(): void
    {
        $this->web->join(self::reader(9, 12));
        new PagePictureBatches($this->second)->join(self::reader(9, 10));

        self::assertEquals([new PagePictureWork(self::batch(9), 0)], $this->media->pending(10));
        $claim = $this->claim(self::batch(9)->key());
        self::assertEquals(new PagePictureDemand([12, 10], false), $this->media->demand($claim));
        self::assertSame([], $this->web->pending(10));
        self::assertNull($this->web->claim(self::batch(9)->key(), $this->worker('b')));
    }

    public function testABookWaitsInTheSameQueueAsThePagesAndIsOneStill(): void
    {
        $book = PagePictureBatch::ofBook(self::batch(9)->source);
        $this->web->admit(self::batch(17));
        $this->web->join(new PagePictureRequest($book, 1, 'a'));

        self::assertSame([$book->key(), self::batch(17)->key()], array_map(static fn (PagePictureWork $work): string => $work->batch->key(), $this->media->pending(10)));
        self::assertEquals($book, $this->claim($book->key())->work->batch);
    }

    public function testABatchThatAReaderWaitsForGoesBeforeTheBatchesAhead(): void
    {
        $this->web->admit(self::batch(9));
        $this->web->admit(self::batch(17));
        $this->web->join(self::reader(33, 40));
        self::assertSame([33, 9, 17], $this->waiting());

        $this->web->watch(self::reader(17, 20));

        self::assertSame([17, 33, 9], $this->waiting(), 'It keeps the time it has waited.');
        $this->web->admit(self::batch(17));
        self::assertSame([17, 33, 9], $this->waiting(), 'Looking ahead takes nothing from a reader who waits.');
    }

    public function testBatchesOfReadersWhoLeftComeAfterAllOthersTheLatestFirst(): void
    {
        $this->web->admit(self::batch(1));
        foreach ([9, 17, 25, 33] as $first) {
            $this->web->join(self::reader($first, $first));
        }
        $this->web->leave(self::reader(9, 9));
        $this->web->leave(self::reader(33, 33));
        $this->stopMarking(25);
        self::assertSame([17, 1, 33, 25, 9], $this->waiting());

        $this->web->watch(self::reader(9, 9));

        self::assertSame([9, 17, 1, 33, 25], $this->waiting(), 'Its reader is back, and it was queued before the other.');
    }

    public function testTheSmallPicturesOfAFileThatIsReadComeBeforeThePagesThatWereLeft(): void
    {
        $source = self::batch(9)->source;
        $small = PagePictureBatch::around($source, 200, 30, 240);
        $this->web->join(self::reader(33, 33));
        $this->web->leave(self::reader(33, 33));
        $this->web->admit($small);
        $this->web->admit(self::batch(41));

        $order = array_map(static fn (PagePictureWork $work): string => $work->batch->key(), $this->media->pending(10));

        self::assertSame([self::batch(41)->key(), $small->key(), self::batch(33)->key()], $order);
    }

    public function testAPageToReadIsClaimedBeforeTheOverviewThatWasAskedForEarlier(): void
    {
        $source = self::batch(9)->source;
        $overview = static fn (int $page): PagePictureBatch => PagePictureBatch::around($source, 200, $page, 240);
        foreach ([1, 25, 49, 73] as $page) {
            $this->web->join(new PagePictureRequest($overview($page), $page, 'a'));
        }
        $words = PagePictureBatch::around($source, 200, 5, null);
        $this->web->admit(self::batch(9));
        $this->web->join(self::reader(1, 5));
        $this->web->join(new PagePictureRequest($words, 5, 'a'));

        $order = array_map(static fn (PagePictureWork $work): string => $work->batch->key(), $this->media->pending(10));

        self::assertSame(
            [self::batch(1)->key(), '0123456789abcdef-words-1', $overview(1)->key(), $overview(25)->key(), $overview(49)->key(), $overview(73)->key(), self::batch(9)->key()],
            $order,
            'The batch ahead, for which nobody waits, stays the last.',
        );
        self::assertEquals($words, $this->media->pending(2)[1]->batch);
    }

    public function testThePagesThatAReaderLeftBehindComeAfterTheOneInSight(): void
    {
        foreach ([1, 9, 17, 25, 33] as $first) {
            $this->web->join(self::reader($first, $first, 'page ' . $first));
        }
        $left = $this->claim(self::batch(1)->key());
        foreach ([1, 9, 17, 25] as $first) {
            $this->web->leave(self::reader($first, $first, 'page ' . $first));
        }

        self::assertEquals(new PagePictureDemand([], true), $this->media->demand($left), 'The running batch has nobody left.');
        self::assertTrue($this->media->defer($left));
        self::assertSame([33, 1, 25, 17, 9], $this->waiting());
    }

    public function testAReaderWhoLeavesTakesNothingFromAnotherOfTheSameBatch(): void
    {
        $this->web->join(self::reader(9, 12, 'a'));
        $this->web->join(self::reader(9, 14, 'b'));
        $claim = $this->claim(self::batch(9)->key());

        $this->web->leave(self::reader(9, 12, 'a'));

        self::assertEquals(new PagePictureDemand([14], false), $this->media->demand($claim));
    }

    public function testAReaderWhoComesWhileTheBatchIsDrawnIsKnownToTheJob(): void
    {
        $this->web->admit(self::batch(9));
        $claim = $this->claim(self::batch(9)->key());
        self::assertEquals(new PagePictureDemand([], false), $this->media->demand($claim));

        $this->web->watch(self::reader(9, 15));
        $this->web->join(self::reader(17, 20));
        $this->web->admit(self::batch(25));

        self::assertEquals(new PagePictureDemand([15], true), $this->media->demand($claim));
        self::assertTrue($this->media->renew($claim));
    }

    public function testARequestWithoutAMarkForFiveSecondsNoLongerWaitsAndGoesWithTheNextOne(): void
    {
        $this->web->join(self::reader(9, 12, 'of a web worker that died'));
        $claim = $this->claim(self::batch(9)->key());
        $this->stopMarking(9, 4);
        self::assertSame([12], $this->media->demand($claim)->pages);

        $this->stopMarking(9, 6);

        self::assertSame([], $this->media->demand($claim)->pages);
        $this->web->watch(self::reader(9, 14, 'b'));
        self::assertSame('[14]', $this->first->fetchOne("SELECT jsonb_path_query_array(waiting, '$[*].page')::text FROM page_picture_batches"));
    }

    public function testOnlyABatchThatCanBeClaimedMakesAnotherOneGiveWay(): void
    {
        $this->web->admit(self::batch(9));
        $claim = $this->claim(self::batch(9)->key());
        $this->web->join(self::reader(17, 17));
        $other = $this->media->claim(self::batch(17)->key(), $this->worker('b'));
        self::assertNotNull($other);
        self::assertFalse($this->media->demand($claim)->elsewhere, 'Another worker draws it.');

        $this->media->fail($other, DocumentOutcome::Damaged);

        self::assertFalse($this->media->demand($claim)->elsewhere, 'Nobody draws it before it is asked for again.');
    }

    public function testAQueuedBatchTakesOverTheFileAsTheLatestScanFoundIt(): void
    {
        $this->web->join(self::reader(9, 12));
        $moved = new PagePictureBatch(new DocumentSource('/media/moved.pdf', '0123456789abcdef', 2000, 1_798_600_000), 1600, 9, 16);

        $this->web->admit($moved);

        self::assertEquals($moved, $this->media->pending(1)[0]->batch);
        $found = new PagePictureBatch(new DocumentSource('/media/found.pdf', '0123456789abcdef', 3000, 1_798_700_000), 1600, 9, 16);
        self::assertEquals($found, $this->web->watch(new PagePictureRequest($found, 10, 'b'))?->batch);
        $claim = $this->claim($found->key());
        self::assertSame([12, 10], $this->media->demand($claim)->pages);
        $this->web->admit(self::batch(9));
        self::assertEquals($claim->work, $this->web->watch(self::reader(9, 12)), 'A job keeps the file that it draws.');
    }

    public function testBatchesThatNobodyAsksForAreRemoved(): void
    {
        foreach ([1 => 61, 9 => 59] as $first => $minutesAgo) {
            $this->web->admit(self::batch($first));
            $this->age($first, $minutesAgo * 60);
        }
        foreach ([17, 25] as $first) {
            $this->web->join(self::reader($first, $first));
            $this->age($first, 7200);
        }
        $this->stopMarking(17);
        foreach ([33 => 25, 41 => 23] as $first => $hoursAgo) {
            $this->web->join(self::reader($first, $first));
            $this->media->fail($this->claim(self::batch($first)->key()), DocumentOutcome::Damaged);
            $this->age($first, $hoursAgo * 3600);
        }
        $this->web->join(self::reader(49, 49));
        $this->claim(self::batch(49)->key());
        $this->age(49, 7200);
        $this->stopMarking(49);

        $this->media->removeAbandoned();

        self::assertSame([9, 25, 41, 49], $this->first->fetchFirstColumn('SELECT first_page FROM page_picture_batches ORDER BY first_page'));
    }

    public function testADrawnBatchLeavesNoRowAndCanBeAskedForAgain(): void
    {
        $this->web->join(self::reader(9, 12));
        $claim = $this->claim(self::batch(9)->key());

        self::assertTrue($this->media->renew($claim));
        self::assertTrue($this->media->complete($claim));

        self::assertNull($this->web->watch(self::reader(9, 12)));
        self::assertFalse($this->media->renew($claim));
        $this->web->join(self::reader(9, 9));
        self::assertCount(1, $this->media->pending(10));
    }

    public function testTheBatchOfADeadWorkerIsClaimedAgainAndItsOldClaimChangesNothing(): void
    {
        $this->web->join(self::reader(9, 12));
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
        $this->web->join(self::reader(9, 12));
        foreach (['a', 'b', 'c'] as $worker) {
            self::assertNotNull($this->media->claim($key, $this->worker($worker)));
            $this->loseLease();
        }

        self::assertNull($this->media->claim($key, $this->worker('d')));

        $failed = $this->web->watch(self::reader(9, 12));
        self::assertSame([true, null], [$failed?->failed, $failed?->outcome]);
        self::assertSame([], $this->media->pending(10));
        self::assertNotNull($failed);
        self::assertFalse($this->web->reopen($failed, self::batch(9)), 'It would end the next worker, and the playback of everybody with it.');
        $this->age(9, 25 * 3600);
        $this->media->removeAbandoned();
        self::assertNull($this->web->watch(self::reader(9, 12)), 'After a day it can be tried again.');
    }

    public function testAnOrderlyEndForgetsTheWorkersThatDied(): void
    {
        $key = self::batch(9)->key();
        $this->web->join(self::reader(9, 12));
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
        $this->web->join(self::reader(9, 12));

        self::assertTrue($this->media->defer($this->claim(self::batch(9)->key())));

        self::assertSame([9], $this->waiting());
    }

    public function testAFailureStaysUntilOneReaderReopensIt(): void
    {
        $key = self::batch(9)->key();
        $this->web->join(self::reader(9, 12));
        self::assertTrue($this->media->fail($this->claim($key), DocumentOutcome::LimitReached));
        $failed = $this->web->watch(self::reader(9, 12));

        self::assertTrue($failed?->failed);
        self::assertSame(DocumentOutcome::LimitReached, $failed->outcome);
        self::assertSame([], $this->media->pending(10));
        self::assertNull($this->media->claim($key, $this->worker()));
        $this->web->join(self::reader(9, 14));
        self::assertTrue($this->web->watch(self::reader(9, 12))?->failed, 'An admission alone reopens nothing.');

        $moved = new PagePictureBatch(new DocumentSource('/media/moved.pdf', '0123456789abcdef', 2000, 1_798_600_000), 1600, 9, 16);
        self::assertTrue($this->web->reopen($failed, $moved));
        $this->web->join(self::reader(17, 17));
        self::assertSame([9, 17], $this->waiting(), 'The reader who reopened it waits.');
        self::assertFalse($this->media->reopen($failed, self::batch(9)), 'A second reader who saw the same failure.');
        self::assertEquals($moved, $this->media->pending(1)[0]->batch);

        self::assertTrue($this->media->fail($this->claim($key), null));
        self::assertFalse($this->web->reopen($failed, $moved), 'The failure of a later attempt.');
        self::assertNull($this->web->watch(self::reader(9, 12))?->outcome);
    }

    public function testARowThatAnotherSessionHoldsMakesNoReaderWait(): void
    {
        $this->web->join(self::reader(9, 12));
        $this->web->join(self::reader(17, 17));
        $this->first->executeStatement("SET lock_timeout = '300ms'");
        $this->second->beginTransaction();
        $this->second->executeStatement('UPDATE page_picture_batches SET updated_at = updated_at WHERE batch_key = ?', [self::batch(9)->key()]);

        self::assertFalse($this->web->watch(self::reader(9, 14))?->failed, 'The request learns how the batch stands.');
        $this->web->leave(self::reader(9, 12));
        $this->web->join(self::reader(25, 30));
        $this->web->watch(self::reader(17, 20));
        $this->second->commit();

        self::assertSame([12], $this->media->demand($this->claim(self::batch(9)->key()))->pages);
        $this->web->watch(self::reader(9, 14));
        $this->web->leave(self::reader(9, 12));
        self::assertSame(['[14]', '[17, 20]', '[30]'], $this->first->fetchFirstColumn("SELECT jsonb_path_query_array(waiting, '$[*].page')::text FROM page_picture_batches ORDER BY first_page"));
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

    /** The requests for the batch marked their entries last so many seconds ago. */
    private function stopMarking(int $first, int $seconds = 6): void
    {
        $this->first->executeStatement(
            "UPDATE page_picture_batches SET waiting = (SELECT jsonb_agg(entry || jsonb_build_object('at', extract(epoch FROM clock_timestamp()) - ?::integer)) FROM jsonb_array_elements(waiting) AS entry) WHERE batch_key = ?",
            [$seconds, self::batch($first)->key()],
        );
    }

    private function age(int $first, int $seconds): void
    {
        $this->first->executeStatement(
            "UPDATE page_picture_batches SET updated_at = clock_timestamp() - ? * interval '1 second' WHERE batch_key = ?",
            [$seconds, self::batch($first)->key()],
        );
    }

    private static function batch(int $first): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000), 1600, $first, $first + 7);
    }

    private static function reader(int $first, int $page, ?string $token = null): PagePictureRequest
    {
        return new PagePictureRequest(self::batch($first), $page, $token ?? 'reader of ' . $page);
    }
}
