<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\AdministratorActionPage;

/** The stored administrator actions of the past year. */
interface AdministratorActionLogInterface
{
    /** Newest first, without the records past the year that the purge has yet to delete. */
    public function page(int $limit, int $offset): AdministratorActionPage;

    /**
     * Deletes the records past the year, except those another transaction holds.
     *
     * @return int the number of deleted records
     */
    public function purgeExpired(): int;
}
