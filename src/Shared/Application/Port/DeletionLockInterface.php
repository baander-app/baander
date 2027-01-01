<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Application\DTO\DeletionLimits;

/**
 * Keeps the deletions of titles and the departures of accounts apart: a departing account locks its rows of many
 * titles, and a deleted title the rows of many accounts. No other transaction takes this lock.
 *
 * Every method needs the open transaction that it is for. The lock comes before every other one of the transaction,
 * and the limits hold until the transaction ends.
 */
interface DeletionLockInterface
{
    /** Deletions of titles pass each other. */
    public function shareForTitles(DeletionLimits $limits): void;

    public function holdForAccount(DeletionLimits $limits): void;

    /** Changes the limit of a whole statement, once the transaction holds what it deletes. */
    public function limitStatements(int $milliseconds): void;

    /**
     * Lets the transaction commit without a wait for the disk, for which it would hold its locks. A crash of the
     * database within a second after the commit can undo it.
     */
    public function commitBeforeTheDisk(): void;
}
