<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Pdf\PdfOutcome;

/** The queue of page pictures between the web server, which admits batches, and the media worker. */
interface PagePictureBatchesInterface
{
    /**
     * Queues the batch unless its row exists. A queued batch for which nobody waited yet takes the
     * requested page over, and with it its place before the others of that kind.
     */
    public function admit(PagePictureBatch $batch): void;

    /** Null once the batch is drawn. */
    public function find(string $key): ?PagePictureWork;

    /**
     * The batches no live claim holds: those a reader waits for first, then the longest waiting.
     *
     * @return list<PagePictureWork>
     */
    public function pending(int $limit): array;

    /** Null when another claim holds the batch, and when it is drawn or failed. */
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim;

    /** False once the claim has lapsed; this holds for the three methods below as well. */
    public function renew(PagePictureClaim $claim): bool;

    /** Removes the row: the pictures speak for the batch from now on. */
    public function complete(PagePictureClaim $claim): bool;

    /** Puts the batch back into the queue. */
    public function defer(PagePictureClaim $claim): bool;

    public function fail(PagePictureClaim $claim, ?PdfOutcome $outcome): bool;

    /**
     * Queues a failed batch again, with the file and the requested page of the given one. Of several
     * readers who found one failure only the first reopens it, and a later failure stays.
     */
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool;
}
