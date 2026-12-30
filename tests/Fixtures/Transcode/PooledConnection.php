<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use Doctrine\DBAL\Connection;
use LogicException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;

/**
 * A web worker's connection to no database, which counts how often a request gives it back to its pool.
 *
 * @implements ContextualProxy<Connection>
 * @implements ServicePool<Connection>
 */
final class PooledConnection extends Connection implements ContextualProxy, ServicePool
{
    public int $releases = 0;

    public function __construct()
    {
    }

    public function getServicePool(): ServicePool
    {
        return $this;
    }

    public static function staticProxyConstructor(ServicePool $servicePool): never
    {
        throw new LogicException('The test has its connection already.');
    }

    public function get(): Connection
    {
        return $this;
    }

    public function releaseFromCoroutine(int $cId): void
    {
        ++$this->releases;
    }

    public function getAssignedCount(): int
    {
        return 0;
    }

    public function getFreeCount(): int
    {
        return 0;
    }

    public function getInstancesLimit(): int
    {
        return 1;
    }
}
