<?php

declare(strict_types=1);

namespace App\Shared\Application\DTO;

/** How long the transaction of a deletion waits before it gives way, in milliseconds. */
final readonly class DeletionLimits
{
    /**
     * @param int $turn      for the lock of the deletions, while the transaction holds nothing
     * @param int $lock      for another transaction that holds a row; PostgreSQL begins anew for each one
     * @param int $statement for a whole statement, with its work and all of its waits
     */
    public function __construct(
        public int $turn,
        public int $lock,
        public int $statement,
    ) {
    }
}
