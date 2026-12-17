<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

use Closure;

/**
 * Download work for the media worker. The worker runs a download work item in a child process on a
 * video slot that no live playback needs, and takes the slot back when live work waits for one:
 * the child then stops its command, keeps what it finished and gives the item back.
 */
interface DownloadWorkSourceInterface
{
    /**
     * The work items a child may claim now, in the order they take free slots: estimates oldest
     * first, then a download whose worker stopped without giving it back, then paused downloads,
     * then queued ones, each oldest first.
     *
     * @return list<DownloadWorkItem>
     */
    public function claimable(int $limit): array;

    /** How many work items may run at once on a worker with this many video slots. */
    public function slotLimit(int $videoSlots): int;

    /**
     * Claims the work item for the holder and runs it in this child until it is done, it ends, the
     * slot is taken back or a stop is requested. An item that is not claimable is left alone.
     *
     * @param string $holder names this child's claim: unique to the child's slot launch
     * @param Closure(): bool $stopRequested true once the worker stops; the item goes back to the queue
     */
    public function run(string $key, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void;
}
