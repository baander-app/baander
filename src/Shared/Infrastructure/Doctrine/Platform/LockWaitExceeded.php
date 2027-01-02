<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Application\Exception\LockWaitFault;
use Doctrine\DBAL\Exception\DriverException;

/**
 * A lock wait passed the connection's or the transaction's `lock_timeout`, and the transaction rolled back. Whether the
 * request committed another one before is for CommittedWork to say.
 */
final class LockWaitExceeded extends DriverException implements LockWaitFault
{
    /** PostgreSQL's lock_not_available. */
    public const string SQLSTATE = '55P03';
}
