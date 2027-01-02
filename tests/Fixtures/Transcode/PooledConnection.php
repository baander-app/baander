<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use Doctrine\DBAL\Connection;
use LogicException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\LifecycleServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;

/**
 * A web worker's connection to no database, which counts how often a request gives it back to its pool.
 *
 * @implements ContextualProxy<Connection>
 * @implements LifecycleServicePool<Connection>
 */
final class PooledConnection extends Connection implements ContextualProxy, LifecycleServicePool
{
    public int $releases = 0;
    public bool $isInTransaction = false;

    public function __construct()
    {
    }

    public function isTransactionActive(): bool
    {
        return $this->isInTransaction;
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

    public function lentTo(int $cId): self
    {
        return $this;
    }

    public function releaseFromCoroutine(int $cId): void
    {
        ++$this->releases;
    }

    public function resetAssigned(int $cId): void
    {
    }

    public function releaseAssigned(int $cId): void
    {
    }

    public function drainFree(): void
    {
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
