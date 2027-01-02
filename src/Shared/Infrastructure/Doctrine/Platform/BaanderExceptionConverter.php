<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;

/**
 * Names the two limits on queries, the limit on the wait for a server connection and the use of one connection by two
 * coroutines, and recognizes a connection that a cancelled query left unusable.
 */
final readonly class BaanderExceptionConverter implements ExceptionConverter
{
    /**
     * What pdo_pgsql says of a query whose coroutine Swoole cancelled: nothing, because its result never came. libpq
     * still expects that result, so the connection cannot serve another query.
     */
    private const string ABANDONED_QUERY = '/\bGeneral error: 7\s*$/';

    public function __construct(private ExceptionConverter $inner)
    {
    }

    public function convert(Exception $exception, ?Query $query): DriverException
    {
        return match (true) {
            $exception->getSQLState() === LockWaitExceeded::SQLSTATE => new LockWaitExceeded($exception, $query),
            $exception->getSQLState() === QueryTimeExceeded::SQLSTATE => new QueryTimeExceeded($exception, $query),
            ConnectionWaitExceeded::isReportedBy($exception->getMessage()) => new ConnectionWaitExceeded($exception, $query),
            ConnectionInUse::isReportedBy($exception->getMessage()) => new ConnectionInUse($exception, $query),
            preg_match(self::ABANDONED_QUERY, $exception->getMessage()) === 1 => new ConnectionLost($exception, $query),
            default => $this->inner->convert($exception, $query),
        };
    }
}
