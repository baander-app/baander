<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Application\Exception\QueryTimeFault;
use Doctrine\DBAL\Exception\DriverException;

/**
 * A statement passed the connection's or the transaction's `statement_timeout`, and the transaction
 * rolled back. The same request would run as long again, so unlike a RetryableFault this one asks for
 * no second attempt.
 */
final class QueryTimeExceeded extends DriverException implements QueryTimeFault
{
    /** PostgreSQL's query_canceled, which an administrator's cancellation reports as well. */
    public const string SQLSTATE = '57014';

    /** Names the fault in the error's details, by which the clients know not to repeat the request. */
    public const string REASON = 'query_time_limit';
}
