<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

/**
 * The media worker launch's record of its children and the slots they hold, which the web side's
 * slot counts read while the launch holds its deployment lease. The record is advisory: a write the
 * database did not take is retried, never fatal.
 */
interface MediaSlotRecordInterface
{
    /**
     * Deletes the rows of the namespace's other launches while this launch holds the active lease.
     *
     * @throws \Throwable when the database refuses the delete
     */
    public function removeOtherLaunches(): void;

    /**
     * Rewrites this launch's rows to the given children in one transaction.
     *
     * @param list<MediaSlotHolder> $holders
     *
     * @return bool false when the database did not take the write, which the record has logged
     *
     * @throws \Throwable when the set violates a constraint of the record, which is a defect
     */
    public function sync(array $holders): bool;
}
