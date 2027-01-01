<?php

declare(strict_types=1);

namespace App\Shared\Application\Exception;

/** Another transaction kept a lock for longer than this one was to wait, and the database rolled this one back. */
interface LockWaitFault extends RetryableFault
{
}
