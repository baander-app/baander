<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

/** The database connection that a request or a streamed response of the web server has borrowed. */
interface PooledDatabaseInterface
{
    /**
     * Gives it back, outside a transaction, before work that takes long and needs no database. The next query
     * borrows again; what was loaded before can no longer be saved.
     */
    public function release(): void;
}
