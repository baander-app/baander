<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Application\Exception\RetryableFault;
use Doctrine\DBAL\Exception\DriverException;

/** A lock wait passed the connection's or the transaction's `lock_timeout`, and the transaction rolled back. */
final class LockWaitExceeded extends DriverException implements RetryableFault
{
    /** PostgreSQL's lock_not_available. */
    public const string SQLSTATE = '55P03';
}
