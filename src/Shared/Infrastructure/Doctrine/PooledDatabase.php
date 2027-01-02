<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Application\Port\PooledDatabaseInterface;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\LifecycleServicePool;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The database services that a web worker's pools lend to a request until it ends. Each of the three
 * pools holds as many instances as the deployment profile gives a web worker connections.
 *
 * ServicePoolContainer::releaseFromCoroutine() would also empty the request stack, the security token and
 * the log context while the request still runs.
 */
#[AsAlias(PooledDatabaseInterface::class)]
final readonly class PooledDatabase implements PooledDatabaseInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private Connection $connection,
        #[Autowire(service: 'doctrine.dbal.default_connection.event_manager')]
        private EventManager $events,
        private Swoole $swoole,
    ) {
    }

    public function isInTransaction(): bool
    {
        $connection = $this->borrowed($this->connection);

        return $connection instanceof Connection && $connection->isTransactionActive();
    }

    /**
     * Whether release() would drop changes of entities: those that were persisted or removed and not flushed, and
     * with $computesAll every changed entity. Computing them runs the entities' prePersist callbacks, so it is for
     * the tests.
     */
    public function hasUnsavedChanges(bool $computesAll): bool
    {
        $manager = $this->borrowed($this->manager);
        if (!$manager instanceof EntityManagerInterface || !$manager->isOpen()) {
            return false;
        }
        $work = $manager->getUnitOfWork();
        if ($computesAll) {
            $work->computeChangeSets();
        }

        return $work->getScheduledEntityInsertions() !== [] || $work->getScheduledEntityUpdates() !== [] || $work->getScheduledEntityDeletions() !== []
            || $work->getScheduledCollectionUpdates() !== [] || $work->getScheduledCollectionDeletions() !== [];
    }

    /**
     * Gives them back before a wait, outside a transaction. The next query borrows again; entities that
     * the request loaded before are detached.
     */
    public function release(): void
    {
        // The entity manager comes first, because clearing it asks the event manager for listeners.
        foreach ([$this->manager, $this->connection, $this->events] as $service) {
            if ($service instanceof ContextualProxy) {
                $service->getServicePool()->releaseFromCoroutine($this->swoole->getCoroutineId());
            }
        }
    }

    /** What the coroutine holds of a pooled service, which the pool's proxy would borrow to answer; null when it holds none. */
    private function borrowed(object $service): ?object
    {
        if (!$service instanceof ContextualProxy) {
            return $service;
        }
        $pool = $service->getServicePool();

        return $pool instanceof LifecycleServicePool ? $pool->lentTo($this->swoole->getCoroutineId()) : null;
    }
}
