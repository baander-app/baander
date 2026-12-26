<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;

/** Names the two limits on queries, which DBAL reports as plain driver exceptions. */
final readonly class BaanderExceptionConverter implements ExceptionConverter
{
    public function __construct(private ExceptionConverter $inner)
    {
    }

    public function convert(Exception $exception, ?Query $query): DriverException
    {
        return match ($exception->getSQLState()) {
            LockWaitExceeded::SQLSTATE => new LockWaitExceeded($exception, $query),
            QueryTimeExceeded::SQLSTATE => new QueryTimeExceeded($exception, $query),
            default => $this->inner->convert($exception, $query),
        };
    }
}
