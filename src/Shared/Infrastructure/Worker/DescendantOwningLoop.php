<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

/**
 * A cooperative loop whose passes launch child processes that outlive the pass. Its host closes
 * admission before a planned exit and drains the children before any exit, because a process
 * that reserves descendants must leave none behind.
 */
interface DescendantOwningLoop extends CooperativeLoop
{
    /** Later passes launch no new child; they keep reaping and serving the children already running. */
    public function closeAdmission(): void;

    public function holdsDescendants(): bool;

    /**
     * Asks every child to stop and reaps them within the loop's deadline.
     *
     * @throws \RuntimeException when a child outlives the deadline, so its descendants are uncertain
     */
    public function drain(): void;
}
