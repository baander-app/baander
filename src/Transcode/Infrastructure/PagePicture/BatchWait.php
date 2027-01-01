<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Shared\Infrastructure\Swoole\Async;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;

/** Queues a batch for a request of the web server and lets it wait for what the media worker makes of it. */
final readonly class BatchWait
{
    private const float POLL_SECONDS = 0.05;

    /** @param float $lookSeconds between two looks of a waiting request at the queue; the file is looked for more often */
    public function __construct(
        private PagePictureBatchesInterface $batches,
        private PooledDatabase $database,
        private WaitingClient $client,
        private float $waitSeconds = 20.0,
        private float $lookSeconds = 1.0,
    ) {
    }

    /**
     * A failure that was there before this reader is tried again; one that comes while the reader
     * waits ends the wait, so that a reader waits for one attempt at most. Between two looks at the
     * queue the request holds no connection, so waiting readers cannot use up the web worker's few.
     *
     * @param int                $page the page that the reader waits for, which is drawn first; 1 for a book
     * @param callable(): ?string $find the path of what the reader waits for; null until it is there
     *
     * @throws PagePictureFailedException
     * @throws PagePictureBusyException also when the client has gone, where nobody reads the answer
     */
    public function for(PagePictureBatch $batch, int $page, callable $find): string
    {
        $request = new PagePictureRequest($batch, $page, bin2hex(random_bytes(8)));
        $deadline = hrtime(true) + (int) ($this->waitSeconds * 1e9);
        $lookAt = 0;
        $isFirstLook = true;
        do {
            if ($this->client->hasLeft()) {
                $this->batches->leave($request);
                throw new PagePictureBusyException();
            }
            $looks = hrtime(true) >= $lookAt;
            // The file is looked for after the row, because a job publishes its files before it ends its row.
            $work = $looks ? $this->batches->watch($request) : null;
            $file = $find();
            if ($file !== null) {
                $this->batches->leave($request);

                return $file;
            }
            if ($looks) {
                $this->keepQueued($request, $work, $isFirstLook);
                $this->database->release();
                $lookAt = hrtime(true) + (int) ($this->lookSeconds * 1e9);
                $isFirstLook = false;
            }
            Async::sleep(self::POLL_SECONDS);
        } while (hrtime(true) < $deadline);

        // The client asks again in two seconds, and its mark keeps the place of the batch until then.
        throw new PagePictureBusyException();
    }

    private function keepQueued(PagePictureRequest $request, ?PagePictureWork $work, bool $isFirstLook): void
    {
        if ($work === null) {
            // New, or done before, and its file left the cache since.
            $this->batches->join($request);
        } elseif ($work->failed && $isFirstLook) {
            $this->batches->reopen($work, $request->batch);
        } elseif ($work->failed) {
            $this->batches->leave($request);
            throw new PagePictureFailedException($work->outcome);
        }
    }
}
