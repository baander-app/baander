<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The database services that a web worker's pools lend to a request until it ends. Each of the three
 * pools holds as many instances as the deployment profile gives a web worker connections.
 *
 * ServicePoolContainer::releaseFromCoroutine() would also empty the request stack, the security token and
 * the log context while the request still runs.
 */
final readonly class PooledDatabase
{
    public function __construct(
        private EntityManagerInterface $manager,
        private Connection $connection,
        #[Autowire(service: 'doctrine.dbal.default_connection.event_manager')]
        private EventManager $events,
        private Swoole $swoole,
    ) {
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
}
