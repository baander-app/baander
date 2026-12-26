<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** DriverManager::getConnection() for tests that hand application code a connection of their own. */
final class RecordedConnection
{
    /**
     * @param array<string, mixed> $params as DriverManager and DsnParser define them
     */
    public static function open(#[\SensitiveParameter] array $params, ?Configuration $configuration = null): Connection
    {
        $configuration = $configuration === null ? new Configuration() : clone $configuration;
        $configuration->setMiddlewares([...$configuration->getMiddlewares(), new LockOrderMiddleware()]);

        return DriverManager::getConnection($params, $configuration);
    }
}
