<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;

/**
 * Two coroutines use one connection: a query came while another one waited for its result. The connection stays open,
 * because the other coroutine may be in a transaction, whose next statement would otherwise run on a new connection
 * and outside of it.
 */
final class ConnectionInUse extends DriverException
{
    private const string MESSAGE = '/\banother command is already in progress\b/';

    public function __construct(Exception $driverException, ?Query $query)
    {
        parent::__construct($driverException, $query);
        $this->message = 'Two coroutines use one database connection. ' . $this->message;
    }

    public static function isReportedBy(string $message): bool
    {
        return preg_match(self::MESSAGE, $message) === 1;
    }
}
