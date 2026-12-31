<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;

/** The queue of page pictures between the web server, which admits batches, and the media worker. */
interface PagePictureBatchesInterface
{
    /**
     * Queues the batch unless its row exists. A queued one takes the file over as the given batch names
     * it, and the requested page too, unless a reader still waits for another page.
     */
    public function admit(PagePictureBatch $batch): void;

    /** The batch as it stands, marked as waited for from now on. Null once it is drawn. */
    public function watch(string $key): ?PagePictureWork;

    /**
     * The batches no live claim holds: those a reader waits for now, the oldest first; then those whose
     * readers left, the latest first; then those drawn ahead.
     *
     * @return list<PagePictureWork>
     */
    public function pending(int $limit): array;

    /** Removes the batches that have waited an hour without a reader, and failures older than a day. */
    public function removeAbandoned(): void;

    /**
     * Null when another claim holds the batch, and when it is drawn or failed. A batch whose workers died three
     * times in a row fails here, without a reason.
     */
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim;

    /** False once the claim has lapsed; this holds for the three methods below as well. */
    public function renew(PagePictureClaim $claim): bool;

    /** Removes the row: the pictures speak for the batch from now on. */
    public function complete(PagePictureClaim $claim): bool;

    /** Puts the batch back into the queue. */
    public function defer(PagePictureClaim $claim): bool;

    public function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome): bool;

    /**
     * Queues a failed batch again, with the file and the requested page of the given one. Of several
     * readers who found one failure only the first reopens it, and a later failure stays. So does a batch that
     * three workers died with, until removeAbandoned() takes it away after a day.
     */
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool;
}
