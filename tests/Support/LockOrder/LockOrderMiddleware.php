<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * Records the locking statements of each transaction the application opens, for the backend runner's check of
 * lock orders. It does nothing unless the runner names a directory for the records.
 */
final class LockOrderMiddleware implements Middleware
{
    public const string DIRECTORY = 'BAANDER_LOCK_ORDERS';

    #[\Override]
    public function wrap(Driver $driver): Driver
    {
        $directory = getenv(self::DIRECTORY);
        if (!is_string($directory) || $directory === '') {
            return $driver;
        }

        return new class($driver, $directory) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly string $directory)
            {
                parent::__construct($driver);
            }

            #[\Override]
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new RecordingConnection(parent::connect($params), $this->directory);
            }
        };
    }
}
