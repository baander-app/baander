<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Tells a query that got no answer from one whose answer is an error. The same query can succeed a
 * moment later only in the first case. Whether it changed anything is open. Everything that is not
 * listed here counts as an answer, so that a fault of the code or the schema is never waited out.
 */
final class UnansweredQuery
{
    private const array STATES = [
        // The connection was not established, was refused for now or is gone.
        '08000', '08001', '08003', '08006', '53300', '57P01', '57P02', '57P03',
        // A time limit ended the statement, its wait for a lock or its session.
        QueryTimeExceeded::SQLSTATE, LockWaitExceeded::SQLSTATE, '25P03', '25P04', '57P05',
        // The server rolled it back in favour of another transaction.
        '40001', '40P01',
    ];

    /** Looks at the causes of an error as well, because adapters wrap the driver's. */
    public static function caused(\Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DriverException) {
                return $cause instanceof ConnectionLost || $cause instanceof ConnectionWaitExceeded
                    || (in_array($cause->getSQLState(), self::STATES, true) && ConnectionRefusal::of($cause) === null);
            }
        }

        return false;
    }
}
