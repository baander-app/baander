<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureDemand;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;

/** The queue of page pictures between the web server, which admits batches, and the media worker. */
interface PagePictureBatchesInterface
{
    /** Queues the batch ahead of its readers unless its row exists. A queued one takes the file over as the given batch names it. */
    public function admit(PagePictureBatch $batch): void;

    /** Queues the batch of the request, or adds the request to those that wait for it, also while it is drawn. */
    public function join(PagePictureRequest $request): void;

    /**
     * The batch as it stands, with the request marked as waiting from now on and the file taken over as in admit().
     * Null once the batch is drawn. When another session writes the row at this moment, the mark comes with the next call.
     */
    public function watch(PagePictureRequest $request): ?PagePictureWork;

    /** Ends the wait of the request alone. One that ends without this counts for five seconds after its last mark. */
    public function leave(PagePictureRequest $request): void;

    /**
     * The batches no live claim holds: those that requests wait for now, the oldest first; then those drawn
     * ahead, the oldest first; then those whose readers left, the latest first.
     *
     * @return list<PagePictureWork>
     */
    public function pending(int $limit): array;

    /** Removes the batches that have been queued for an hour and that nobody waits for, and failures older than a day. */
    public function removeAbandoned(): void;

    /**
     * Null when another claim holds the batch, and when it is drawn or failed. A batch whose workers died three
     * times in a row fails here, without a reason.
     */
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim;

    /** False once the claim has lapsed; this holds for complete(), defer() and fail() as well. */
    public function renew(PagePictureClaim $claim): bool;

    /** What a claimed batch goes by when it chooses its next page or gives way. */
    public function demand(PagePictureClaim $claim): PagePictureDemand;

    /** Removes the row: the pictures speak for the batch from now on. */
    public function complete(PagePictureClaim $claim): bool;

    /** Puts the batch back into the queue. */
    public function defer(PagePictureClaim $claim): bool;

    public function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome): bool;

    /**
     * Queues a failed batch again, with the file of the given one. Of several readers who found one failure only
     * the first reopens it, and a later failure stays. So does a batch that three workers died with, until
     * removeAbandoned() takes it away after a day.
     */
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool;
}
