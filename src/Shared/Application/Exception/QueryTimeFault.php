<?php

declare(strict_types=1);

namespace App\Shared\Application\Exception;

/** A statement took longer than it was allowed to, its waits for locks included, and the database rolled back. */
interface QueryTimeFault extends ServerFault
{
}
