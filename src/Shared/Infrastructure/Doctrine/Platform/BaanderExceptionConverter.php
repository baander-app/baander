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
 * coroutines, and recognizes a connection that a cancelled query or the network left unusable.
 */
final readonly class BaanderExceptionConverter implements ExceptionConverter
{
    /**
     * What pdo_pgsql says of a query whose coroutine Swoole cancelled: nothing, because its result never came. libpq
     * still expects that result, so the connection cannot serve another query.
     */
    private const string ABANDONED_QUERY = '/\bGeneral error: 7\s*$/';

    /**
     * What libpq says itself of a connection that the network ended, as tcp_user_timeout does, and then of every later
     * query on it. It never connects again by itself. Doctrine knows only the two messages of a server that closed the
     * connection, and keeps the dead one after any other.
     */
    private const string LOST_CONNECTION = '/\bGeneral error: 7\s+(?:could not (?:receive data from|send data to) server\b'
        . '|no connection to the server\b|connection not open\b|lost synchronization with server\b'
        . '|SSL (?:SYSCALL error|connection has been closed unexpectedly)\b)/';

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
            preg_match(self::ABANDONED_QUERY, $exception->getMessage()) === 1,
            preg_match(self::LOST_CONNECTION, $exception->getMessage()) === 1 => new ConnectionLost($exception, $query),
            default => $this->inner->convert($exception, $query),
        };
    }
}
