<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Application\Exception\RetryableFault;
use Doctrine\DBAL\Exception\ConnectionException;

/**
 * No server connection came free within the pooler's `query_wait_timeout`. PgBouncer assigns one for a whole
 * transaction, so PostgreSQL has seen nothing of the transaction that waited. Whether the request committed
 * another one before is for CommittedWork to say. A connection that is lost in the middle is Doctrine's
 * ConnectionLost: whether its transaction was committed is then unknown.
 */
final class ConnectionWaitExceeded extends ConnectionException implements RetryableFault
{
    /** PgBouncer's own error, which carries no SQLSTATE that pdo_pgsql reports. */
    private const string MESSAGE = '/\bFATAL:\s+query_wait_timeout\b/';

    public static function isReportedBy(string $message): bool
    {
        return preg_match(self::MESSAGE, $message) === 1;
    }
}
