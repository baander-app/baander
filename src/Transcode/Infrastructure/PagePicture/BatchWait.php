<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Shared\Infrastructure\Swoole\Async;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;

/** Lets a request of the web server wait for what the media worker makes of an admitted batch. */
final readonly class BatchWait
{
    private const float POLL_SECONDS = 0.05;

    /** @param float $lookSeconds between two looks of a waiting request at the queue; the file is looked for more often */
    public function __construct(
        private PagePictureBatchesInterface $batches,
        private PooledDatabase $database,
        private float $waitSeconds = 20.0,
        private float $lookSeconds = 1.0,
    ) {
    }

    /**
     * A failure that was there before this reader is tried again; one that comes while the reader
     * waits ends the wait, so that a reader waits for one attempt at most. Between two looks at the
     * queue the request holds no connection, so waiting readers cannot use up the web worker's few.
     *
     * @param callable(): ?string $find the path of what the reader waits for; null until it is there
     *
     * @throws PagePictureFailedException
     * @throws PagePictureBusyException
     */
    public function for(PagePictureBatch $batch, callable $find): string
    {
        $deadline = hrtime(true) + (int) ($this->waitSeconds * 1e9);
        $lookAt = 0;
        $isFirstLook = true;
        do {
            $looks = hrtime(true) >= $lookAt;
            // The file is looked for after the row, because a job publishes its files before it ends its row.
            $work = $looks ? $this->batches->watch($batch->key()) : null;
            $file = $find();
            if ($file !== null) {
                return $file;
            }
            if ($looks) {
                $this->keepQueued($batch, $work, $isFirstLook);
                $this->database->release();
                $lookAt = hrtime(true) + (int) ($this->lookSeconds * 1e9);
                $isFirstLook = false;
            }
            Async::sleep(self::POLL_SECONDS);
        } while (hrtime(true) < $deadline);

        throw new PagePictureBusyException();
    }

    private function keepQueued(PagePictureBatch $batch, ?PagePictureWork $work, bool $isFirstLook): void
    {
        if ($work === null) {
            // The batch was done, and its file left the cache since.
            $this->batches->admit($batch);
        } elseif ($work->failed && $isFirstLook) {
            $this->batches->reopen($work, $batch);
        } elseif ($work->failed) {
            throw new PagePictureFailedException($work->outcome);
        }
    }
}
